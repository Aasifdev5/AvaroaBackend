@extends('layout.master')

@section('title', 'Wallet Management')

@section('css')
<style>
    .wallet-card {
        transition: all 0.3s ease;
    }
    .wallet-card:hover {
        transform: translateY(-5px);
        box-shadow: 0 10px 30px rgba(0,0,0,0.1);
    }
    .balance-positive {
        color: #38a169;
    }
    .balance-negative {
        color: #e53e3e;
    }
    .stats-card {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        border-radius: 15px;
        padding: 20px;
    }
</style>
@endsection

@section('main_content')
<div class="page-content">
    <div class="container-fluid">

        {{-- Stats Cards --}}
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stats-card">
                    <h6 class="text-white-50">Total Balance</h6>
                    <h3 class="mb-0">{{ number_format($stats['total_balance'], 2) }} Bs</h3>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stats-card">
                    <h6 class="text-white-50">Total Wallets</h6>
                    <h3 class="mb-0">{{ $stats['total_wallets'] }}</h3>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stats-card">
                    <h6 class="text-white-50">Active Wallets</h6>
                    <h3 class="mb-0">{{ $stats['active_wallets'] }}</h3>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stats-card">
                    <h6 class="text-white-50">Blocked Wallets</h6>
                    <h3 class="mb-0">{{ $stats['blocked_wallets'] }}</h3>
                </div>
            </div>
        </div>

        {{-- Filters --}}
        <div class="card mb-4">
            <div class="card-body">
                <form method="GET" class="row g-3">
                    <div class="col-md-3">
                        <input type="text" name="search" class="form-control"
                               placeholder="Search driver..." value="{{ request('search') }}">
                    </div>
                    <div class="col-md-2">
                        <select name="status" class="form-select">
                            <option value="">All Status</option>
                            <option value="active" {{ request('status') === 'active' ? 'selected' : '' }}>Active</option>
                            <option value="blocked" {{ request('status') === 'blocked' ? 'selected' : '' }}>Blocked</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <input type="number" name="min_balance" class="form-control"
                               placeholder="Min Balance" value="{{ request('min_balance') }}">
                    </div>
                    <div class="col-md-2">
                        <input type="number" name="max_balance" class="form-control"
                               placeholder="Max Balance" value="{{ request('max_balance') }}">
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-search"></i> Filter
                        </button>
                        <a href="{{ route('wallets.index') }}" class="btn btn-secondary">
                            <i class="fas fa-redo"></i> Reset
                        </a>
                    </div>
                </form>
            </div>
        </div>

        {{-- Wallets Table --}}
        <div class="card">
            <div class="card-header">
                <h4 class="mb-0">Driver Wallets</h4>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Driver</th>
                                <th>Balance</th>
                                <th>Total Credits</th>
                                <th>Total Debits</th>
                                <th>Status</th>
                                <th>Last Updated</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($wallets as $wallet)
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center">
                                        <div class="me-3">
                                            @if($wallet->driver?->user?->profile_photo)
    <img src="{{ asset($wallet->driver->user->profile_photo) }}"
         class="rounded-circle" width="50" height="50">
@else
    <div class="bg-primary rounded-circle d-flex align-items-center justify-content-center text-white"
         style="width: 50px; height: 50px;">
        {{ strtoupper(substr($wallet->driver?->user?->name ?? 'D', 0, 1)) }}
    </div>
@endif
                                        </div>
                                        <div>
                                            <strong>{{ $wallet->driver?->user?->name ?? 'N/A' }}</strong>
                                            <br>
                                            <small class="text-muted">ID: {{ $wallet->driver_id }}</small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <h5 class="{{ $wallet->balance >= 0 ? 'balance-positive' : 'balance-negative' }}">
                                        {{ number_format($wallet->balance, 2) }} Bs
                                    </h5>
                                </td>
                                <td>
                                    <span class="text-success">
                                        +{{ number_format($wallet->total_credits ?? 0, 2) }} Bs
                                    </span>
                                </td>
                                <td>
                                    <span class="text-danger">
                                        -{{ number_format($wallet->total_debits ?? 0, 2) }} Bs
                                    </span>
                                </td>
                                <td>
                                    @if($wallet->is_blocked)
                                        <span class="badge bg-danger">Blocked</span>
                                        @if($wallet->blocked_reason)
                                            <br><small class="text-muted">{{ Str::limit($wallet->blocked_reason, 20) }}</small>
                                        @endif
                                    @else
                                        <span class="badge bg-success">Active</span>
                                    @endif
                                </td>
                                <td>{{ $wallet->updated_at->diffForHumans() }}</td>
                                <td>
                                    <a href="{{ route('wallets.show', $wallet) }}" class="btn btn-sm btn-info">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                    <button class="btn btn-sm btn-warning adjust-balance-btn"
                                            data-id="{{ $wallet->id }}"
                                            data-driver="{{ $wallet->driver?->user?->name }}"
                                            data-balance="{{ $wallet->balance }}">
                                        <i class="fas fa-sliders-h"></i>
                                    </button>
                                    <button class="btn btn-sm {{ $wallet->is_blocked ? 'btn-success' : 'btn-danger' }} toggle-block-btn"
                                            data-id="{{ $wallet->id }}"
                                            data-status="{{ $wallet->is_blocked }}">
                                        <i class="fas {{ $wallet->is_blocked ? 'fa-unlock' : 'fa-ban' }}"></i>
                                    </button>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="7" class="text-center py-4 text-muted">
                                    No wallets found
                                </td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{ $wallets->links() }}
            </div>
        </div>
    </div>
</div>

{{-- Adjust Balance Modal --}}
<div class="modal fade" id="adjustBalanceModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="adjustBalanceForm">
                <div class="modal-header">
                    <h5 class="modal-title">Adjust Balance</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="adjust_wallet_id" name="wallet_id">
                    <p>Driver: <strong id="adjust_driver_name"></strong></p>
                    <p>Current Balance: <strong id="adjust_current_balance"></strong> Bs</p>

                    <div class="mb-3">
                        <label class="form-label">Adjustment Type</label>
                        <select class="form-select" name="type" required>
                            <option value="credit">Credit (Add)</option>
                            <option value="debit">Debit (Subtract)</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Amount (Bs)</label>
                        <input type="number" name="amount" class="form-control"
                               step="0.01" min="0.01" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Reason</label>
                        <textarea name="reason" class="form-control" rows="3" required></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Confirm Adjustment</button>
                </div>
            </form>
        </div>
    </div>
</div>

{{-- Block Reason Modal --}}
<div class="modal fade" id="blockReasonModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="blockReasonForm">
                <div class="modal-header">
                    <h5 class="modal-title">Block Wallet</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="block_wallet_id" name="wallet_id">
                    <div class="mb-3">
                        <label class="form-label">Reason for Blocking</label>
                        <textarea name="reason" class="form-control" rows="3" required></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Block Wallet</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
$(document).ready(function() {
    // Adjust Balance
    $('.adjust-balance-btn').click(function() {
        const id = $(this).data('id');
        const driver = $(this).data('driver');
        const balance = $(this).data('balance');

        $('#adjust_wallet_id').val(id);
        $('#adjust_driver_name').text(driver);
        $('#adjust_current_balance').text(balance);
        $('#adjustBalanceModal').modal('show');
    });

    $('#adjustBalanceForm').submit(function(e) {
        e.preventDefault();
        const walletId = $('#adjust_wallet_id').val();

        Swal.fire({
            title: 'Processing...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        $.ajax({
            url: `/admin/wallets/${walletId}/adjust-balance`,
            method: 'POST',
            data: $(this).serialize(),
            headers: {'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')},
            success: function(response) {
                Swal.fire({
                    icon: 'success',
                    title: 'Success!',
                    text: response.message,
                    timer: 2000
                }).then(() => location.reload());
            },
            error: function(xhr) {
                Swal.fire({
                    icon: 'error',
                    title: 'Error!',
                    text: xhr.responseJSON?.message || 'Failed to adjust balance'
                });
            }
        });
    });

    // Toggle Block
    $('.toggle-block-btn').click(function() {
        const id = $(this).data('id');
        const isBlocked = $(this).data('status');

        if (isBlocked) {
            // Unblock directly
            Swal.fire({
                title: 'Unblock Wallet?',
                text: 'This will allow the driver to use their wallet again.',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Yes, Unblock',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    toggleBlockStatus(id, '');
                }
            });
        } else {
            // Show reason modal for blocking
            $('#block_wallet_id').val(id);
            $('#blockReasonModal').modal('show');
        }
    });

    $('#blockReasonForm').submit(function(e) {
        e.preventDefault();
        const walletId = $('#block_wallet_id').val();
        const reason = $(this).find('[name="reason"]').val();

        $('#blockReasonModal').modal('hide');
        toggleBlockStatus(walletId, reason);
    });

    function toggleBlockStatus(walletId, reason) {
        Swal.fire({
            title: 'Processing...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        $.ajax({
            url: `/admin/wallets/${walletId}/toggle-block`,
            method: 'PUT',
            data: {reason: reason},
            headers: {'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')},
            success: function(response) {
                Swal.fire({
                    icon: 'success',
                    title: 'Success!',
                    text: response.message,
                    timer: 2000
                }).then(() => location.reload());
            },
            error: function(xhr) {
                Swal.fire({
                    icon: 'error',
                    title: 'Error!',
                    text: xhr.responseJSON?.message || 'Failed to update status'
                });
            }
        });
    }
});
</script>
@endsection


