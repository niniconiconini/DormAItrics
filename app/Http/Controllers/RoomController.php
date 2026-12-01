<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Resident;
use App\Models\Room;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RoomController extends Controller
{
    // =============================== VIEW PAGE ===============================
    public function index(): View
    {
        // get rooms per dorm
        $query = Room::with(['residents.user'])->withCount('residents');
        if (request('dorm')) {
            $query->where('dorm_name', request('dorm'));
        }

        $rooms = $query->orderby('room_number')->get();
        $roomsByDorm = $rooms->groupBy(fn ($room) => $room->dorm_name);
        $dormsOrder = collect(['Le Berceau', 'Maison Paul', 'Dorm 2'])->mapWithKeys(function ($dorm) use ($roomsByDorm) {
            return [$dorm => $roomsByDorm->get($dorm, collect())];
        })->filter(function ($rooms) {
            return $rooms->isNotEmpty();
        });

        $availableResidents = Resident::with('user')->whereNull('room_id')->whereHas('user', function ($query) {
            $query->where('status', 'Active');
        })->get();

        return view('rooms', ['roomsByDorm' => $dormsOrder, 'availableResidents' => $availableResidents]);
    }

    // =============================== ADD ROOM ===============================
    public function store(Request $request): RedirectResponse
    {

        // validate inputs
        $validated = $request->validate([
            'room_number' => ['required', Rule::unique('rooms')->where(fn ($query) => $query->where('dorm_name', $request->dorm_name))],
            'dorm_name' => 'required',
            'gender' => 'required',
            'capacity' => 'required|integer|min:1',
            'room_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ], [ // for error messages
            'room_number.required' => 'Please enter a room number.',
            'room_number.unique' => 'Room already exists.',
            'gender.required' => 'Please select a gender for the room.',
            'capacity.required' => 'Please select a room capacity.',
            'room_image.required' => 'Please upload a picture of the room',
            'room_image.image' => 'The selected file must be an image.',
            'room_image.max' => 'The image must not exceed 5 MB.',
        ]);

        // validate image input again
        if ($request->hasFile('room_image')) {
            // rename image to match dormNameRoomNumber.ext
            $dormAbbr = match ($request->dorm_name) {
                'Le Berceau' => 'lb',
                'Maison Paul' => 'mp',
                'Dorm 2' => 'dt',
                default => throw new \InvalidArgumentException('Invalid dorm name'),
            };
            $imageName = $dormAbbr.$request->room_number.'.'.$request->file('room_image')->extension();
            // validate image input
            $request->file('room_image')->move(public_path('images/rooms'), $imageName);
            $validated['room_image'] = '/images/rooms/'.$imageName;
        } else {
            $validated['room_image'] = match ((int) $request->capacity) {
                1 => '/images/rooms/1r.jpg',
                2 => '/images/rooms/2r.jpg',
                3 => '/images/rooms/3r.jpg',
                4 => '/images/rooms/4r.jpg',
                8 => '/images/rooms/8r.jpg',
                default => asset('images/rooms/spum.jpg'),
            };
        }

        // validation inputs for capacity depending on dorm
        $allowedCapacities = match ($request->dorm_name) {
            'Le Berceau' => [2, 3, 4, 8],
            'Maison Paul' => [1, 2],
            'Dorm 2' => [4],
            default => [],
        };
        if (! in_array($request->capacity, $allowedCapacities)) {
            return back()->withErrors([
                'capacity' => 'Invalid capacity for the selected dorm.',
            ])->withInput();
        }

        Room::create($validated);
        ActivityLog::create(['user_id' => Auth::id(), 'action_taken' => 'Room Created']);

        return redirect('rooms')
            ->with(['success' => 'Room added successfully!',
                'receipt' => ['action' => 'Added',
                    'room_number' => $validated['room_number'],
                    'dorm_name' => $validated['dorm_name'],
                    'gender' => $validated['gender'],
                    'capacity' => $validated['capacity'],
                    'room_image' => $validated['room_image'],
                ]]);
    }

    // =============================== ASSIGN TO ROOM ===============================
    public function assign(Request $request, Room $room): RedirectResponse
    {
        //
        if (! $request->filled('resident_id')) {
            return back()->with(['error' => 'Please select a resident first.']);
        }

        // check if room is full
        if ($room->residents()->count() >= $room->capacity) {
            return back()->withErrors(['error' => 'Room is already full.']);
        }

        /** @var Resident $resident */
        $resident = Resident::with('user')->findOrFail($request->resident_id);

        // check if resident is already assigned in another room
        if ($resident->room_id !== null) {
            return back()->withErrors(['error' => 'Resident is already assigned to another room.']);
        }

        // check if resident's gender matches the room's gender
        if ($resident->user->gender !== $room->gender) {
            return back()->withErrors(['error' => 'Gender does not match room gender.']);
        }

        // check if resident's preferred room type matches the room's capacity
        if ((int) $resident->room_type !== (int) $room->capacity) {
            return back()->withErrors(['error' => 'Room type preference does not match.']);
        }

        // set gender, accommodation type, and resident type to room by assigning first resident
        $firstOccupant = $room->residents()->with('user')->first();
        if ($firstOccupant) {
            // resident / transient
            if ($resident->accommodation_type !== $firstOccupant->accommodation_type) {
                return back()->withErrors(['error' => 'Accommodation type does not match.']);
            }

            // student / employee
            if ($resident->resident_type !== $firstOccupant->resident_type) {
                return back()->withErrors(['error' => 'Resident type does not match.']);
            }
        }

        $resident->update(['room_id' => $room->id]);
        ActivityLog::create(['user_id' => Auth::id(), 'action_taken' => 'Assigned resident to room']);

        return redirect()->route('rooms.index', ['modal' => 'edit', 'room' => $room->id, 'occupants' => 'open']);
    }

    // =============================== REMOVE FROM ROOM ===============================
    public function removeResident(Resident $resident): RedirectResponse
    {
        $roomID = $resident->room_id;
        $resident->update(['room_id' => null]);

        ActivityLog::create(['user_id' => Auth::id(), 'action_taken' => 'Removed resident from room']);

        return redirect()->route('rooms.index', ['modal' => 'edit', 'room' => $roomID, 'occupants' => 'open']);
    }

    // =============================== EDIT ROOM ===============================
    public function update(Request $request, Room $room): RedirectResponse
    {
        // validate inputs
        $validated = $request->validate([
            'room_number' => ['required', Rule::unique('rooms')->where(fn ($query) => $query->where('dorm_name', $request->dorm_name))->ignore($room->id)],
            'dorm_name' => 'required',
            'gender' => 'required',
            'capacity' => 'required|integer|min:1',
            'room_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ], [ // for error messages
            'room_number.required' => 'Please enter a room number.',
            'room_number.unique' => 'Room already exists.',
            'gender.required' => 'Please select a gender for the room.',
            'capacity.required' => 'Please select a room capacity.',
            'room_image.required' => 'Please upload a picture of the room',
            'room_image.image' => 'The selected file must be an image.',
            'room_image.max' => 'The image must not exceed 5 MB.',
        ]);

        // validate image input again
        if ($request->hasFile('room_image')) {
            // delete old image in project folder to be replaced
            if ($room->room_image && file_exists(public_path($room->room_image))) {
                unlink(public_path($room->room_image));
            }
            // rename new image
            $dormAbbr = match ($request->dorm_name) {
                'Le Berceau' => 'lb',
                'Maison Paul' => 'mp',
                'Dorm 2' => 'dt',
                default => throw new \InvalidArgumentException('Invalid dorm name'),
            };
            $imageName = $dormAbbr.$request->room_number.'.'.$request->file('room_image')->extension();
            // validate image input
            $request->file('room_image')->move(public_path('images/rooms'), $imageName);
            $validated['room_image'] = '/images/rooms/'.$imageName;
        } else {
            $validated['room_image'] = match ((int) $request->capacity) {
                1 => '/images/rooms/1r.jpg',
                2 => '/images/rooms/2r.jpg',
                3 => '/images/rooms/3r.jpg',
                4 => '/images/rooms/4r.jpg',
                8 => '/images/rooms/8r.jpg',
                default => asset('images/rooms/spum.jpg'),
            };
        }

        if ($room->residents()->exists() && $request->gender !== $room->gender) {
            return back()->withErrors(['gender' => 'Cannot change gender while occupants are assigned.']);
        }

        // validation inputs for capacity depending on dorm
        $allowedCapacities = match ($request->dorm_name) {
            'Le Berceau' => [2, 3, 4, 8],
            'Maison Paul' => [1, 2],
            'Dorm 2' => [4],
            default => [],
        };
        if (! in_array((int) $request->capacity, $allowedCapacities)) {
            return back()->withErrors([
                'capacity' => 'Invalid capacity for the selected dorm.',
            ])->withInput();
        }

        $room->update($validated);
        ActivityLog::create(['user_id' => Auth::id(), 'action_taken' => 'Room Updated']);

        return redirect()
            ->route('rooms.index')
            ->with(['success' => 'Room updated successfully!',
                'receipt' => ['action' => 'Updated',
                    'room_number' => $validated['room_number'],
                    'dorm_name' => $validated['dorm_name'],
                    'gender' => $validated['gender'],
                    'capacity' => $validated['capacity'],
                    'room_image' => $validated['room_image'] ?? null,
                ]]);
    }

    // =============================== DELETE ROOM ===============================
    public function destroy(Room $room): RedirectResponse
    {
        // delete image file
        if ($room->room_image && file_exists(public_path($room->room_image))) {
            unlink(public_path($room->room_image));
        }

        $receipt = [
            'action' => 'Deleted',
            'room_number' => $room->room_number,
            'dorm_name' => $room->dorm_name,
            'capacity' => $room->capacity,
            'image_deleted' => basename($room->room_image),
        ];

        $room->delete();
        ActivityLog::create(['user_id' => Auth::id(), 'action_taken' => 'Room Deleted']);

        return redirect()
            ->route('rooms.index')
            ->with(['success' => 'Room deleted successfully.',
                'receipt' => $receipt]);
    }
}
