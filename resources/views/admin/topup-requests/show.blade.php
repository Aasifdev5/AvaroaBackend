@extends('layout.master')

@section('title', 'TopUp Request Details')

@section('css')
<style>
    .detail-card {

        border-radius: 15px;
        padding: 25px;
        box-shadow: 0 2px 15px rgba(0,0,0,0.05);
        margin-bottom: 20px;
    }
    .status-badge {
        padding: 8px 20px;
        border-radius: 30px;
        font-weight: 600;
        font-size: 1rem;
    }
    .status-pending { background: #fef3c7; color: #92400e; }
    .status-approved { background: #d1fae5; color: #065f46; }
    .status-rejected { background: #fee2e2; color: #991b1b; }
    .driver-avatar {
        width: 100px;
        height: 100px;
        border-radius: 50%;
        object-fit: cover;
        border: 3px solid #e5e7eb;
    }
    .driver-avatar-placeholder {
        width: 100px;
        height: 100px;
        border-radius: 50%;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        display: flex;
        align-items: center;
        justify-content: center;
        color: white;
        font-size: 2.5rem;
        font-weight: bold;
        border: 3px solid #e5e7eb;
    }
    .amount-large {
        font-size: 3rem;
        font-weight: 700;
        color: #2d3748;
    }
    .info-row {
        display: flex;
        padding: 12px 0;
        border-bottom: 1px solid #f0f0f0;
    }
    .info-label {
        width: 150px;
        font-weight: 600;
        color: #6b7280;
    }
    .info-value {
        flex: 1;
        color: #1f2937;
    }
    .timeline {
        position: relative;
        padding-left: 30px;
    }
    .timeline-item {
        position: relative;
        padding-bottom: 25px;
    }
    .timeline-item::before {
        content: '';
        position: absolute;
        left: -22px;
        top: 5px;
        width: 12px;
        height: 12px;
        border-radius: 50%;
        background: #667eea;
    }
    .timeline-item::after {
        content: '';
        position: absolute;
        left: -17px;
        top: 17px;
        width: 2px;
        height: calc(100% - 12px);
        background: #e5e7eb;
    }
    .timeline-item:last-child::after {
        display: none;
    }
    .timeline-time {
        font-size: 0.85rem;
        color: #6b7280;
        margin-bottom: 5px;
    }
    .timeline-title {
        font-weight: 600;
        color: #1f2937;
        margin-bottom: 5px;
    }
    .timeline-desc {
        color: #6b7280;
        font-size: 0.9rem;
    }
    .proof-image {
        max-width: 100%;
        max-height: 400px;
        border-radius: 10px;
        cursor: pointer;
        transition: transform 0.2s;
    }
    .proof-image:hover {
        transform: scale(1.02);
    }
    .action-buttons {
        display: flex;
        gap: 10px;
        margin-top: 20px;
    }
</style>
@endsection

@section('main_content')
<div class="page-content">
    <div class="container-fluid">

        {{-- Header --}}
        <div class="row mb-4">
            <div class="col-12">
                <a href="{{ route('topup-requests.index') }}" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Requests
                </a>
            </div>
        </div>

        {{-- Request Header --}}
        <div class="detail-card">
            <div class="d-flex justify-content-between align-items-center flex-wrap">
                <div>
                    <h4 class="mb-2">TopUp Request #{{ $topUpRequest->id }}</h4>
                    <p class="text-muted mb-0">
                        <i class="far fa-clock me-1"></i>
                        Created: {{ $topUpRequest->created_at->format('d M Y, H:i') }}
                    </p>
                </div>
                <div>
                    <span class="status-badge status-{{ $topUpRequest->status }}">
                        {{ ucfirst($topUpRequest->status) }}
                    </span>
                </div>
            </div>
        </div>

        <div class="row">
            {{-- Left Column --}}
            <div class="col-md-5">
                {{-- Driver Information --}}
                <div class="detail-card">
                    <h5 class="mb-4">
                        <i class="fas fa-user me-2 text-primary"></i>
                        Driver Information
                    </h5>

                    <div class="text-center mb-4">
                        @if($topUpRequest->driver?->user?->profile_photo)
    <img src="{{ asset($topUpRequest->driver->user->profile_photo) }}"
         class="rounded-circle" width="50" height="50">
@else
    <div class="bg-primary rounded-circle d-flex align-items-center justify-content-center text-white"
         style="width: 50px; height: 50px;">
        {{ strtoupper(substr($topUpRequest->driver?->user?->name ?? 'D', 0, 1)) }}
    </div>
@endif
                        <h5 class="mt-3 mb-1">{{ $topUpRequest->driver?->user?->name ?? 'N/A' }}</h5>
                        <p class="text-muted">Driver ID: {{ $topUpRequest->driver_id }}</p>
                    </div>

                    <div class="info-row">
                        <span class="info-label">Email</span>
                        <span class="info-value">{{ $topUpRequest->driver?->user?->email ?? 'N/A' }}</span>
                    </div>

                    <div class="info-row">
                        <span class="info-label">Phone</span>
                        <span class="info-value">{{ $topUpRequest->driver?->user?->phone ?? 'N/A' }}</span>
                    </div>

                    <div class="info-row">
                        <span class="info-label">WhatsApp</span>
                        <span class="info-value">
                            @if($topUpRequest->driver?->user?->whatsapp_number)
                                <a href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $topUpRequest->driver->user->whatsapp_number) }}"
                                   target="_blank" class="text-success">
                                    {{ $topUpRequest->driver->user->whatsapp_number }}
                                    <i class="fab fa-whatsapp ms-1"></i>
                                </a>
                            @else
                                N/A
                            @endif
                        </span>
                    </div>
                </div>

                {{-- Wallet Information --}}
                <div class="detail-card">
                    <h5 class="mb-4">
                        <i class="fas fa-wallet me-2 text-success"></i>
                        Wallet Information
                    </h5>

                    <div class="info-row">
                        <span class="info-label">Current Balance</span>
                        <span class="info-value">
                            <strong class="{{ ($topUpRequest->wallet->balance ?? 0) >= 0 ? 'text-success' : 'text-danger' }}">
                                {{ number_format($topUpRequest->wallet->balance ?? 0, 2) }} Bs
                            </strong>
                        </span>
                    </div>

                    <div class="info-row">
                        <span class="info-label">Wallet Status</span>
                        <span class="info-value">
                            @if($topUpRequest->wallet?->is_blocked)
                                <span class="badge bg-danger">Blocked</span>
                            @else
                                <span class="badge bg-success">Active</span>
                            @endif
                        </span>
                    </div>

                    @if($topUpRequest->wallet?->is_blocked && $topUpRequest->wallet->blocked_reason)
                    <div class="info-row">
                        <span class="info-label">Block Reason</span>
                        <span class="info-value text-danger">{{ $topUpRequest->wallet->blocked_reason }}</span>
                    </div>
                    @endif
                </div>
            </div>

            {{-- Right Column --}}
            <div class="col-md-7">
                {{-- Request Details --}}
                <div class="detail-card">
                    <h5 class="mb-4">
                        <i class="fas fa-info-circle me-2 text-info"></i>
                        Request Details
                    </h5>

                    <div class="text-center mb-4">
                        <span class="amount-large">{{ number_format($topUpRequest->amount, 2) }} Bs</span>
                        <p class="text-muted mt-2">Requested Amount</p>
                    </div>

                    <div class="info-row">
                        <span class="info-label">Payment Method</span>
                        <span class="info-value">
                            @if($topUpRequest->method === 'WHATSAPP')
                                <i class="fab fa-whatsapp text-success me-1"></i> WhatsApp
                            @elseif($topUpRequest->method === 'BANK_TRANSFER')
                                <i class="fas fa-university text-primary me-1"></i> Bank Transfer
                            @elseif($topUpRequest->method === 'QR')
                                <i class="fas fa-qrcode text-info me-1"></i> QR Code
                            @else
                                {{ $topUpRequest->method }}
                            @endif
                        </span>
                    </div>

                    @if($topUpRequest->proof_file_url)
                    <div class="info-row">
                        <span class="info-label">Payment Proof</span>
                        <span class="info-value">
                            <a href="{{ asset('storage/'.$topUpRequest->proof_file_url) }}"
                               target="_blank" class="btn btn-sm btn-outline-primary">
                                <i class="fas fa-image me-1"></i> View Proof
                            </a>
                        </span>
                    </div>
                    @endif

                    @if($topUpRequest->status !== 'pending')
                    <div class="info-row">
                        <span class="info-label">Reviewed By</span>
                        <span class="info-value">
                            {{ $topUpRequest->reviewer?->name ?? 'N/A' }}
                            @if($topUpRequest->reviewer)
                                <br><small class="text-muted">{{ $topUpRequest->reviewer->email }}</small>
                            @endif
                        </span>
                    </div>

                    <div class="info-row">
                        <span class="info-label">Review Note</span>
                        <span class="info-value">
                            {{ $topUpRequest->review_note ?? 'No note provided' }}
                        </span>
                    </div>

                    <div class="info-row">
                        <span class="info-label">Reviewed At</span>
                        <span class="info-value">
                            {{ $topUpRequest->updated_at->format('d M Y, H:i') }}
                        </span>
                    </div>
                    @endif

                    {{-- Action Buttons --}}
                    @if($topUpRequest->status === 'pending')
                    <div class="action-buttons">
                        <button class="btn btn-success btn-lg flex-grow-1 approve-btn"
                                data-id="{{ $topUpRequest->id }}"
                                data-amount="{{ $topUpRequest->amount }}"
                                data-driver="{{ $topUpRequest->driver?->user?->name }}">
                            <i class="fas fa-check-circle me-2"></i> Approve Request
                        </button>
                        <button class="btn btn-danger btn-lg flex-grow-1 reject-btn"
                                data-id="{{ $topUpRequest->id }}">
                            <i class="fas fa-times-circle me-2"></i> Reject Request
                        </button>
                    </div>
                    @endif
                </div>

                {{-- Timeline --}}
                <div class="detail-card">
                    <h5 class="mb-4">
                        <i class="fas fa-history me-2 text-warning"></i>
                        Request Timeline
                    </h5>

                    <div class="timeline">
                        <div class="timeline-item">
                            <div class="timeline-time">
                                {{ $topUpRequest->created_at->format('d M Y, H:i') }}
                            </div>
                            <div class="timeline-title">
                                <i class="fas fa-plus-circle text-primary me-1"></i>
                                Request Created
                            </div>
                            <div class="timeline-desc">
                                Driver submitted a top-up request for {{ number_format($topUpRequest->amount, 2) }} Bs
                                via {{ $topUpRequest->method }}
                            </div>
                        </div>

                        @if($topUpRequest->status === 'approved')
                        <div class="timeline-item">
                            <div class="timeline-time">
                                {{ $topUpRequest->updated_at->format('d M Y, H:i') }}
                            </div>
                            <div class="timeline-title">
                                <i class="fas fa-check-circle text-success me-1"></i>
                                Request Approved
                            </div>
                            <div class="timeline-desc">
                                Approved by {{ $topUpRequest->reviewer?->name ?? 'Admin' }}
                                @if($topUpRequest->review_note)
                                    <br><em>"{{ $topUpRequest->review_note }}"</em>
                                @endif
                            </div>
                        </div>
                        @endif

                        @if($topUpRequest->status === 'rejected')
                        <div class="timeline-item">
                            <div class="timeline-time">
                                {{ $topUpRequest->updated_at->format('d M Y, H:i') }}
                            </div>
                            <div class="timeline-title">
                                <i class="fas fa-times-circle text-danger me-1"></i>
                                Request Rejected
                            </div>
                            <div class="timeline-desc">
                                Rejected by {{ $topUpRequest->reviewer?->name ?? 'Admin' }}
                                @if($topUpRequest->review_note)
                                    <br><em>"{{ $topUpRequest->review_note }}"</em>
                                @endif
                            </div>
                        </div>
                        @endif
                    </div>
                </div>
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
                    <h5 class="modal-title">
                        <i class="fas fa-check-circle me-2"></i>
                        Approve TopUp Request
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="approve_request_id" name="request_id">

                    <div class="text-center mb-3">
                        <p class="mb-1">Driver</p>
                        <h5 id="approve_driver_name"></h5>
                        <p class="mb-1 mt-2">Amount</p>
                        <h4 class="text-success" id="approve_amount"></h4>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Review Note (Optional)</label>
                        <textarea name="review_note" class="form-control" rows="3"
                                  placeholder="Add any notes about this approval..."></textarea>
                    </div>

                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        Approving this request will credit the driver's wallet with the requested amount.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">
                        <i class="fas fa-check me-1"></i> Confirm Approval
                    </button>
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
                    <h5 class="modal-title">
                        <i class="fas fa-times-circle me-2"></i>
                        Reject TopUp Request
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="reject_request_id" name="request_id">

                    <div class="mb-3">
                        <label class="form-label">Rejection Reason <span class="text-danger">*</span></label>
                        <textarea name="review_note" class="form-control" rows="4"
                                  placeholder="Explain why this request is being rejected..." required></textarea>
                    </div>

                    <div class="alert alert-warning">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        This action cannot be undone. The driver will be notified of the rejection.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">
                        <i class="fas fa-times me-1"></i> Confirm Rejection
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
$(document).ready(function() {
    // Approve
    $('.approve-btn').click(function() {
        const id = $(this).data('id');
        const amount = $(this).data('amount');
        const driver = $(this).data('driver');

        $('#approve_request_id').val(id);
        $('#approve_amount').text(amount + ' Bs');
        $('#approve_driver_name').text(driver);
        $('#approveModal').modal('show');
    });

    $('#approveForm').submit(function(e) {
        e.preventDefault();
        const requestId = $('#approve_request_id').val();

        Swal.fire({
            title: 'Processing Approval...',
            text: 'Please wait while we process the request',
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
                    timer: 2000,
                    showConfirmButton: true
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
            text: 'Please wait while we process the request',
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
                    timer: 2000,
                    showConfirmButton: true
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

