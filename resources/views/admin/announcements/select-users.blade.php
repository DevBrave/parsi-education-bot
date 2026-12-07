@extends('admin.layout')

@section('title', 'Select announcement recipients')

@section('content')
    <div class="card">
        <div class="card-header">
            <div>
                <h1>Select recipients</h1>
                <p>{{ $announcement->title }} · {{ $selectedCount }} selected</p>
            </div>
            <a class="btn btn-secondary" href="{{ route('admin.announcements.show', $announcement) }}">Back to draft</a>
        </div>
        <form method="GET" action="{{ route('admin.announcements.select-users', $announcement) }}" style="padding: 1rem 1.5rem;">
            <label for="user_search">Search users</label>
            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; margin-top: 0.35rem;">
                <input type="text" id="user_search" name="search" value="{{ $search }}" maxlength="100" placeholder="Name, username, or major" style="flex: 1; min-width: 12rem;">
                <button class="btn btn-secondary" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-secondary" href="{{ route('admin.announcements.select-users', $announcement) }}">Clear</a>
                @endif
            </div>
        </form>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr><th scope="col">Name</th><th scope="col">Username</th><th scope="col">Major</th><th scope="col">Selection</th></tr>
                </thead>
                <tbody>
                    @forelse ($users as $user)
                        @php($isSelected = in_array($user->id, $selectedIds, true))
                        <tr>
                            <td>{{ trim($user->first_name.' '.$user->last_name) }}</td>
                            <td>{{ $user->username ? '@'.$user->username : '—' }}</td>
                            <td>
                                @if ($user->program)
                                    {{ $user->program->name }} ({{ $user->program->degree_level }})
                                @else
                                    Unassigned
                                @endif
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.announcements.select-user', $announcement) }}">
                                    @csrf
                                    <input type="hidden" name="user_id" value="{{ $user->id }}">
                                    <input type="hidden" name="selected" value="{{ $isSelected ? 0 : 1 }}">
                                    <button class="btn {{ $isSelected ? 'btn-secondary' : 'btn-primary' }} btn-sm" type="submit">{{ $isSelected ? 'Remove' : 'Select' }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4">No eligible users found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $users->links() }}
    </div>
@endsection
