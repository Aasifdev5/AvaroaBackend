@extends('layout.master')

@section('title', 'TopUp Requests Management')

@section('css')
<style>
    .status-pending { background: ; color: #fff; }
    .status-approved { background: ; color: #065f46; }
    .status-rejected { background: ; color: #991b1b; }
    .request-card {
        border-left: 4px solid;
        transition: all 0.3s ease;
    }
    .request-card:hover {
        box-shadow: 0 5px 20px rgba(0,0,0,0.1);
    }
    .request-card.pending { border-left-color: #f59e0b; }
    .request-card.approved { border-left-color: #10b981; }
    .request-card.rejected { border-left-color: #ef4444; }
</style>
@endsection

@section('main_content')
<div class="page-content">
    <div class="container-fluid">

        {{-- Stats --}}
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="card bg-warning text-white">
                    <div class="card-body">
                        <h6>Pending</h6>
                        <h3>{{ $stats['pending'] }}</h3>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card bg-success text-white">
                    <div class="card-body">
                        <h6>Approved</h6>
                        <h3>{{ $stats['approved'] }}</h3>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card bg-danger text-white">
                    <div class="card-body">
                        <h6>Rejected</h6>
                        <h3>{{ $stats['rejected'] }}</h3>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card bg-info text-white">
                    <div class="card-body">
                        <h6>Total Approved Amount</h6>
                        <h3>{{ number_format($stats['total_amount'], 2) }} Bs</h3>
                    </div>
                </div>
            </div>
        </div>

        {{-- Filters --}}
        <div class="card mb-4">
            <div class="card-body">
                <form method="GET" class="row g-3">
                    <div class="col-md-3">
                        <input type="text" name="search" class="form-control"
                               placeholder="Search by driver or ID" value="{{ request('search') }}">
                    </div>
                    <div class="col-md-2">
                        <select name="status" class="form-select">
                            <option value="">All Status</option>
                            <option value="pending" {{ request('status') === 'pending' ? 'selected' : '' }}>Pending</option>
                            <option value="approved" {{ request('status') === 'approved' ? 'selected' : '' }}>Approved</option>
                            <option value="rejected" {{ request('status') === 'rejected' ? 'selected' : '' }}>Rejected</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <select name="method" class="form-select">
                            <option value="">All Methods</option>
                            <option value="WHATSAPP" {{ request('method') === 'WHATSAPP' ? 'selected' : '' }}>WhatsApp</option>
                            <option value="BANK_TRANSFER" {{ request('method') === 'BANK_TRANSFER' ? 'selected' : '' }}>Bank Transfer</option>
                            <option value="QR" {{ request('method') === 'QR' ? 'selected' : '' }}>QR</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-search"></i> Filter
                        </button>
                        <a href="{{ route('topup-requests.index') }}" class="btn btn-secondary">
                            <i class="fas fa-redo"></i> Reset
                        </a>
                    </div>
                </form>
            </div>
        </div>

        {{-- Requests List --}}
        <div class="card">
            <div class="card-header">
                <h4 class="mb-0">TopUp Requests</h4>
            </div>
            <div class="card-body">
                @forelse($requests as $request)
                <div class="request-card {{ $request->status }} card mb-3">
                    <div class="card-body">
                        <div class="row align-items-center">
                            <div class="col-md-3">
                                <div class="d-flex align-items-center">
                                    <div class="me-3">
                                       @if($request->driver?->user?->profile_photo)
    <img src="{{ asset($request->driver->user->profile_photo) }}"
         class="rounded-circle" width="50" height="50">
@else
    <div class="bg-primary rounded-circle d-flex align-items-center justify-content-center text-white"
         style="width: 50px; height: 50px;">
        {{ strtoupper(substr($request->driver?->user?->name ?? 'D', 0, 1)) }}
    </div>
@endif
                                    </div>
                                    <div>
                                        <strong>{{ $request->driver?->user?->name ?? 'N/A' }}</strong>
                                        <br>
                                        <small class="text-muted">Request #{{ $request->id }}</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <h4 class="mb-0">{{ number_format($request->amount, 2) }} Bs</h4>
                                <small class="text-muted">{{ $request->method }}</small>
                            </div>
                            <div class="col-md-2">
<span class="badge status-badge status-{{ $request->status }}">
                                        @if ($request->status == 'pending')
                                            ⏳
                                        @elseif($request->status == 'approved')
                                            ✅
                                        @elseif($request->status == 'rejected')
                                            ❌
                                        @endif
                                        {{ ucfirst($request->status) }}
                                    </span>
                                    </div>
                            <div class="col-md-2">
                                <small class="text-muted">
                                    {{ $request->created_at->format('d M Y H:i') }}
                                </small>
                            </div>
                            <div class="col-md-3 text-end">
                                @if($request->status === 'pending')
                                    <button class="btn btn-sm btn-success approve-btn"
                                            data-id="{{ $request->id }}"
                                            data-amount="{{ $request->amount }}"
                                            data-driver="{{ $request->driver?->user?->name }}">
                                        <i class="fas fa-check"></i> Approve
                                    </button>
                                    <button class="btn btn-sm btn-danger reject-btn"
                                            data-id="{{ $request->id }}">
                                        <i class="fas fa-times"></i> Reject
                                    </button>
                                @endif
                                <a href="{{ route('topup-requests.show', $request) }}"
                                   class="btn btn-sm btn-info">
                                    <i class="fas fa-eye"></i>
                                </a>
                            </div>
                        </div>

                        @if($request->review_note)
                        <div class="row mt-3">
                            <div class="col-12">
                                <div class="alert alert-secondary mb-0">
                                    <strong>Review Note:</strong> {{ $request->review_note }}
                                    @if($request->reviewer)
                                        <br><small>Reviewed by: {{ $request->reviewer->name }}</small>
                                    @endif
                                </div>
                            </div>
                        </div>
                        @endif
                    </div>
                </div>
                @empty
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-inbox fa-3x mb-3"></i>
                    <h5>No top-up requests found</h5>
                </div>
                @endforelse

                {{ $requests->links() }}
            </div>
        </div>
    </div>
</div>

{{-- Approve Modal --}}
<div class="modal fade" id="approveModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="approveForm">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">Approve TopUp Request</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="approve_request_id" name="request_id">
                    <p>Driver: <strong id="approve_driver_name"></strong></p>
                    <p>Amount: <strong id="approve_amount"></strong> Bs</p>

                    <div class="mb-3">
                        <label class="form-label">Review Note (Optional)</label>
                        <textarea name="review_note" class="form-control" rows="3"
                                  placeholder="Add any notes about this approval..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">Confirm Approval</button>
                </div>
            </form>
        </div>
    </div>
</div>

{{-- Reject Modal --}}
<div class="modal fade" id="rejectModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="rejectForm">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title">Reject TopUp Request</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="reject_request_id" name="request_id">
                    <div class="mb-3">
                        <label class="form-label">Rejection Reason <span class="text-danger">*</span></label>
                        <textarea name="review_note" class="form-control" rows="3"
                                  placeholder="Explain why this request is being rejected..." required></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Confirm Rejection</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
$(document).ready(function() {
    // Approve
    $('.approve-btn').click(function() {
        const id = $(this).data('id');
        const amount = $(this).data('amount');
        const driver = $(this).data('driver');

        $('#approve_request_id').val(id);
        $('#approve_amount').text(amount);
        $('#approve_driver_name').text(driver);
        $('#approveModal').modal('show');
    });

    $('#approveForm').submit(function(e) {
        e.preventDefault();
        const requestId = $('#approve_request_id').val();

        Swal.fire({
            title: 'Processing Approval...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        $.ajax({
            url: `/admin/topup-requests/${requestId}/approve`,
            method: 'POST',
            data: $(this).serialize(),
            headers: {'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')},
            success: function(response) {
                $('#approveModal').modal('hide');
                Swal.fire({
                    icon: 'success',
                    title: 'Approved!',
                    text: response.message,
                    timer: 2000
                }).then(() => location.reload());
            },
            error: function(xhr) {
                Swal.fire({
                    icon: 'error',
                    title: 'Error!',
                    text: xhr.responseJSON?.message || 'Failed to approve request'
                });
            }
        });
    });

    // Reject
    $('.reject-btn').click(function() {
        const id = $(this).data('id');
        $('#reject_request_id').val(id);
        $('#rejectModal').modal('show');
    });

    $('#rejectForm').submit(function(e) {
        e.preventDefault();
        const requestId = $('#reject_request_id').val();

        Swal.fire({
            title: 'Processing Rejection...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        $.ajax({
            url: `/admin/topup-requests/${requestId}/reject`,
            method: 'POST',
            data: $(this).serialize(),
            headers: {'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')},
            success: function(response) {
                $('#rejectModal').modal('hide');
                Swal.fire({
                    icon: 'success',
                    title: 'Rejected!',
                    text: response.message,
                    timer: 2000
                }).then(() => location.reload());
            },
            error: function(xhr) {
                Swal.fire({
                    icon: 'error',
                    title: 'Error!',
                    text: xhr.responseJSON?.message || 'Failed to reject request'
                });
            }
        });
    });
});
</script>
@endsection

