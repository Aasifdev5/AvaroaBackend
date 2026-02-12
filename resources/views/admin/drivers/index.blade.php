@extends('layout.master')

@section('title', 'Drivers Management')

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
                <h4 class="card-title mb-0">Drivers List</h4>

                <a href="{{ route('drivers.create') }}" class="btn btn-success btn-sm">
                    <i class="fas fa-plus"></i> Add Driver
                </a>
            </div>

            <div class="card-body">

                <!-- Bulk Delete -->
                <button id="bulk-delete-btn" class="btn btn-danger mb-3" disabled>
                    <i class="fas fa-trash-alt"></i> Delete Selected
                </button>

                <div class="table-responsive">
                    <table class="table table-bordered table-hover" id="basic-1">
                        <thead>
                        <tr>
                            <th><input type="checkbox" id="select-all"></th>
                            <th>ID</th>
                            <th>Name</th>
                            <th>License</th>
                            <th>Status</th>
                            <th>Online</th>
                            <th>Score</th>
                            <th>Acceptance %</th>
                            <th>Actions</th>
                        </tr>
                        </thead>

                        <tbody>
                        @forelse($drivers as $driver)
                            <tr>
                                <td>
                                    <input type="checkbox" class="row-checkbox" value="{{ $driver->id }}">
                                </td>

                                <td>{{ $driver->id }}</td>
                                <td>{{ $driver->user?->name ?? '—' }}</td>
                                <td>{{ $driver->license_number ?? '—' }}</td>

                                <td>
                                    <span class="badge bg-{{ $driver->status == 'available' ? 'success' : ($driver->status == 'busy' ? 'warning' : 'secondary') }}">
                                        {{ ucfirst($driver->status) }}
                                    </span>
                                </td>

                                <td>
                                    {!! $driver->is_online
                                        ? '<span class="text-success fw-bold">Yes</span>'
                                        : '<span class="text-muted">No</span>' !!}
                                </td>

                                <td>{{ number_format($driver->score ?? 0,2) }}</td>
                                <td>{{ number_format($driver->acceptance_rate ?? 0,1) }}%</td>

                                <td>
                                    <a href="{{ route('drivers.edit',$driver) }}" class="btn btn-sm btn-info">
                                        <i class="fas fa-edit"></i>
                                    </a>

                                    <button type="button"
                                            class="btn btn-sm btn-danger btn-delete-ajax"
                                            data-url="{{ route('drivers.destroy',$driver) }}">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center py-4 text-muted">
                                    No drivers found.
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


@push('scripts')
<script>
$(function(){

    /* ===============================
       SELECT ALL
    ===============================*/
    $(document).on('change','#select-all',function(){
        $('.row-checkbox').prop('checked',this.checked);
        toggleBulkBtn();
    });

    $(document).on('change','.row-checkbox',toggleBulkBtn);

    function toggleBulkBtn(){
        $('#bulk-delete-btn').prop(
            'disabled',
            $('.row-checkbox:checked').length === 0
        );
    }


    /* ===============================
       BULK DELETE
    ===============================*/
    $(document).on('click','#bulk-delete-btn',function(){

        let ids = $('.row-checkbox:checked').map(function(){
            return $(this).val();
        }).get();

        if(!ids.length) return;

        Swal.fire({
            title:'Delete selected drivers?',
            text:`You are deleting ${ids.length} record(s)`,
            icon:'warning',
            showCancelButton:true,
            confirmButtonColor:'#d33',
            confirmButtonText:'Yes delete'
        }).then(res=>{

            if(!res.isConfirmed) return;

            $.post("{{ route('drivers.bulk.delete') }}",{
                ids:ids,
                _token:"{{ csrf_token() }}"
            })
            .done(function(r){

                if(r.success){
                    Swal.fire({
                        icon:'success',
                        title:'Deleted',
                        timer:1500,
                        showConfirmButton:false
                    }).then(()=>location.reload());
                }else{
                    Swal.fire('Error',r.message ?? 'Delete failed','error');
                }

            })
            .fail(()=>{
                Swal.fire('Error','Server error','error');
            });

        });
    });

});
</script>
@endpush
