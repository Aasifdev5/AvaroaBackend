@extends('layout.master')

@section('title')
    Trips Management
@endsection

@section('main_content')

<div class="page-content">
    <div class="container-fluid">

        @if(session('success'))
            <div class="alert alert-success alert-dismissible fade show">
                {{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        @if(session('fail'))
            <div class="alert alert-danger alert-dismissible fade show">
                {{ session('fail') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif


        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h4 class="mb-0">Trips List</h4>

                <a href="{{ route('trips.create') }}" class="btn btn-success btn-sm">
                    <i class="fas fa-plus"></i> Create Order
                </a>
            </div>


            <div class="card-body">

                {{-- BULK DELETE --}}
                <button
                    class="btn btn-danger mb-3 bulk-delete-btn"
                    data-url="{{ route('trips.bulk.delete') }}"
                >
                    <i class="fas fa-trash"></i> Delete Selected
                </button>



                <div class="table-responsive">
                    <table class="table table-bordered table-hover">

                        <thead>
                        <tr>
                            <th><input type="checkbox" id="select-all"></th>
                            <th>ID</th>
                            <th>Customer</th>
                            <th>Service</th>
                            <th>Status</th>
                            <th>Driver</th>
                            <th>Created</th>
                            <th>Actions</th>
                        </tr>
                        </thead>


                        <tbody>
                        @forelse ($trips as $trip)
                            <tr>

                                <td>
                                    <input type="checkbox"
                                           class="row-checkbox"
                                           value="{{ $trip->id }}">
                                </td>

                                <td>{{ $trip->id }}</td>

                                <td>{{ $trip->customer?->name ?? '—' }}</td>

                                <td>{{ $trip->service_type }}</td>

                                <td>
                                    <span class="badge bg-{{ $trip->status_color ?? 'secondary' }}">
                                        {{ $trip->status }}
                                    </span>
                                </td>

                                <td>{{ $trip->driver?->user?->name ?? '—' }}</td>

                                <td>{{ $trip->created_at->diffForHumans() }}</td>


                                <td>
                                    {{-- Edit --}}
                                    <a href="{{ route('trips.edit',$trip) }}"
                                       class="btn btn-sm btn-info">
                                        <i class="fas fa-edit"></i>
                                    </a>

                                    {{-- Delete --}}
                                    <button
                                        class="btn btn-sm btn-danger btn-delete-ajax"
                                        data-url="{{ route('trips.destroy',$trip) }}"
                                    >
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </td>

                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="text-center py-4 text-muted">
                                    No Trips found.
                                </td>
                            </tr>
                        @endforelse
                        </tbody>

                    </table>
                </div>




            </div>
        </div>

    </div>
</div>

@endsection
