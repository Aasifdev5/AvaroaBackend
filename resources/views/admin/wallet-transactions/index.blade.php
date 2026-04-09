@extends('layout.master')

@section('title', 'Wallet Transactions')

@section('css')
<style>
    .stats-card {
        background: white;
        border-radius: 15px;
        padding: 20px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.05);
        height: 100%;
    }
    .stats-icon {
        width: 50px;
        height: 50px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
    }
    .transaction-credit {
        color: #10b981;
        font-weight: 600;
    }
    .transaction-debit {
        color: #ef4444;
        font-weight: 600;
    }
    .filter-card {
        background: white;
        border-radius: 15px;
        padding: 20px;
        margin-bottom: 20px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.05);
    }
    .type-badge {
        padding: 5px 12px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 600;
        text-transform: uppercase;
    }
    .type-topup { background: #dbeafe; color: #1e40af; }
    .type-commission { background: #fee2e2; color: #991b1b; }
    .type-adjustment { background: #fef3c7; color: #92400e; }
    .driver-info {
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .driver-avatar-sm {
        width: 35px;
        height: 35px;
        border-radius: 50%;
        object-fit: cover;
    }
    .driver-avatar-placeholder-sm {
        width: 35px;
        height: 35px;
        border-radius: 50%;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        display: flex;
        align-items: center;
        justify-content: center;
        color: white;
        font-size: 0.9rem;
        font-weight: bold;
    }
    .table th {
        background: #f9fafb;
        font-weight: 600;
        color: #4b5563;
    }
    .export-btn {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        border: none;
        padding: 10px 20px;
        border-radius: 10px;
        font-weight: 600;
        transition: all 0.3s;
    }
    .export-btn:hover {
        transform: translateY(-2px);
        box-shadow: 0 5px 20px rgba(102, 126, 234, 0.4);
        color: white;
    }
</style>
@endsection

@section('main_content')
<div class="page-content">
    <div class="container-fluid">

        {{-- Page Header --}}
        <div class="row mb-4">
            <div class="col-md-6">
                <h3 class="mb-0">Wallet Transactions</h3>
                <p class="text-muted">View and manage all wallet transactions</p>
            </div>
            <div class="col-md-6 text-end">
                <a href="{{ route('wallet-transactions.export', request()->query()) }}"
                   class="btn export-btn">
                    <i class="fas fa-download me-2"></i> Export to Excel
                </a>
            </div>
        </div>

        {{-- Stats Cards --}}
        <div class="row mb-4">
            <div class="col-md-3 mb-3">
                <div class="stats-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <p class="text-muted mb-1">Total Credits</p>
                            <h4 class="transaction-credit mb-0">+{{ number_format($stats['total_credits'], 2) }} Bs</h4>
                        </div>
                        <div class="stats-icon" style="background: #d1fae5;">
                            <i class="fas fa-arrow-down text-success"></i>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="stats-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <p class="text-muted mb-1">Total Debits</p>
                            <h4 class="transaction-debit mb-0">-{{ number_format($stats['total_debits'], 2) }} Bs</h4>
                        </div>
                        <div class="stats-icon" style="background: #fee2e2;">
                            <i class="fas fa-arrow-up text-danger"></i>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="stats-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <p class="text-muted mb-1">Today's Volume</p>
                            <h4 class="mb-0 text-dark">{{ number_format($stats['today_volume'], 2) }} Bs</h4>
                        </div>
                        <div class="stats-icon" style="background: #dbeafe;">
                            <i class="fas fa-calendar-day text-primary"></i>
                        </div>
                    </div>
                    <small class="text-muted">{{ $stats['today_transactions'] }} transactions today</small>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="stats-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <p class="text-muted mb-1">Monthly Volume</p>
                            <h4 class="mb-0 text-dark">{{ number_format($stats['month_volume'], 2) }} Bs</h4>
                        </div>
                        <div class="stats-icon" style="background: #fef3c7;">
                            <i class="fas fa-chart-bar text-warning"></i>
                        </div>
                    </div>
                    <small class="text-muted">{{ $stats['total_transactions'] }} total transactions</small>
                </div>
            </div>
        </div>

        {{-- Filters --}}
        <div class="filter-card">
            <form method="GET" id="filterForm">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label">Search</label>
                        <input type="text" name="search" class="form-control"
                               placeholder="ID, Reference, Driver..." value="{{ request('search') }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Transaction Type</label>
                        <select name="type" class="form-select">
                            <option value="">All Types</option>
                            @foreach($types as $type)
                                <option value="{{ $type }}" {{ request('type') === $type ? 'selected' : '' }}>
                                    {{ ucfirst(str_replace('_', ' ', $type)) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Direction</label>
                        <select name="direction" class="form-select">
                            <option value="">All</option>
                            <option value="CREDIT" {{ request('direction') === 'CREDIT' ? 'selected' : '' }}>Credit</option>
                            <option value="DEBIT" {{ request('direction') === 'DEBIT' ? 'selected' : '' }}>Debit</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">From Date</label>
                        <input type="date" name="date_from" class="form-control" value="{{ request('date_from') }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">To Date</label>
                        <input type="date" name="date_to" class="form-control" value="{{ request('date_to') }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Min Amount</label>
                        <input type="number" name="min_amount" class="form-control"
                               placeholder="Min" value="{{ request('min_amount') }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Max Amount</label>
                        <input type="number" name="max_amount" class="form-control"
                               placeholder="Max" value="{{ request('max_amount') }}">
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary me-2">
                            <i class="fas fa-search me-1"></i> Apply Filters
                        </button>
                        <a href="{{ route('wallet-transactions.index') }}" class="btn btn-secondary">
                            <i class="fas fa-redo me-1"></i> Reset
                        </a>
                    </div>
                </div>
            </form>
        </div>

        {{-- Transactions Table --}}
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0">
                    <i class="fas fa-list me-2"></i>
                    Transaction History
                </h5>
                <span class="text-muted">
                    Showing {{ $transactions->firstItem() ?? 0 }} - {{ $transactions->lastItem() ?? 0 }}
                    of {{ $transactions->total() }} transactions
                </span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th style="width: 80px;">ID</th>
                                <th>Driver</th>
                                <th>Type</th>
                                <th>Amount</th>
                                <th>Direction</th>
                                <th>Reference</th>
                                <th>Admin</th>
                                <th>Date & Time</th>
                                <th style="width: 100px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($transactions as $txn)
                            <tr>
                                <td>
                                    <span class="fw-bold">#{{ $txn->id }}</span>
                                </td>
                                <td>
                                    <div class="driver-info">
                                        @if($txn->wallet?->driver?->user?->profile_photo)
                                            <img src="{{ asset('storage/'.$txn->wallet->driver->user->profile_photo) }}"
                                                 class="driver-avatar-sm">
                                        @else
                                            <div class="driver-avatar-placeholder-sm">
                                                {{ strtoupper(substr($txn->wallet?->driver?->user?->name ?? 'D', 0, 1)) }}
                                            </div>
                                        @endif
                                        <div>
                                            <strong>{{ $txn->wallet?->driver?->user?->name ?? 'N/A' }}</strong>
                                            <br>
                                            <small class="text-muted">Driver #{{ $txn->wallet?->driver_id ?? 'N/A' }}</small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    @php
                                        $typeClass = match($txn->type) {
                                            'topup' => 'type-topup',
                                            'commission_debit' => 'type-commission',
                                            'adjustment' => 'type-adjustment',
                                            default => 'bg-secondary text-white'
                                        };
                                        $typeLabel = ucfirst(str_replace('_', ' ', $txn->type));
                                    @endphp
                                    <span class="type-badge {{ $typeClass }}">
                                        {{ $typeLabel }}
                                    </span>
                                </td>
                                <td>
                                    <strong>{{ number_format($txn->amount, 2) }} Bs</strong>
                                </td>
                                <td>
                                    @if($txn->direction === 'CREDIT')
                                        <span class="transaction-credit">
                                            <i class="fas fa-arrow-down me-1"></i> Credit
                                        </span>
                                    @else
                                        <span class="transaction-debit">
                                            <i class="fas fa-arrow-up me-1"></i> Debit
                                        </span>
                                    @endif
                                </td>
                                <td>
                                    @if($txn->reference_type && $txn->reference_id)
                                        <span class="badge bg-light text-dark">
                                            {{ ucfirst($txn->reference_type) }}: {{ $txn->reference_id }}
                                        </span>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td>
                                    @if($txn->admin)
                                        <span class="badge bg-info">{{ $txn->admin->name }}</span>
                                    @else
                                        <span class="text-muted">System</span>
                                    @endif
                                </td>
                                <td>
                                    <div>{{ $txn->created_at->format('d M Y') }}</div>
                                    <small class="text-muted">{{ $txn->created_at->format('H:i') }}</small>
                                </td>
                                <td>
                                    <button class="btn btn-sm btn-outline-info view-details-btn"
                                            data-id="{{ $txn->id }}"
                                            data-bs-toggle="modal"
                                            data-bs-target="#transactionDetailModal{{ $txn->id }}">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="9" class="text-center py-5">
                                    <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                                    <h5 class="text-muted">No transactions found</h5>
                                    <p class="text-muted">Try adjusting your filters</p>
                                </td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            @if($transactions->hasPages())
            <div class="card-footer">
                {{ $transactions->appends(request()->query())->links() }}
            </div>
            @endif
        </div>
    </div>
</div>

{{-- Transaction Detail Modals --}}
@foreach($transactions as $txn)
<div class="modal fade" id="transactionDetailModal{{ $txn->id }}" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fas fa-receipt me-2"></i>
                    Transaction Details #{{ $txn->id }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="text-center mb-4">
                    <h3 class="{{ $txn->direction === 'CREDIT' ? 'text-success' : 'text-danger' }}">
                        {{ $txn->direction === 'CREDIT' ? '+' : '-' }}{{ number_format($txn->amount, 2) }} Bs
                    </h3>
                    <span class="type-badge {{ match($txn->type) {
                        'topup' => 'type-topup',
                        'commission_debit' => 'type-commission',
                        'adjustment' => 'type-adjustment',
                        default => 'bg-secondary text-white'
                    } }}">
                        {{ ucfirst(str_replace('_', ' ', $txn->type)) }}
                    </span>
                </div>

                <table class="table table-bordered">
                    <tr>
                        <th style="width: 40%;">Transaction ID</th>
                        <td>#{{ $txn->id }}</td>
                    </tr>
                    <tr>
                        <th>Driver</th>
                        <td>{{ $txn->wallet?->driver?->user?->name ?? 'N/A' }}</td>
                    </tr>
                    <tr>
                        <th>Driver ID</th>
                        <td>{{ $txn->wallet?->driver_id ?? 'N/A' }}</td>
                    </tr>
                    <tr>
                        <th>Wallet ID</th>
                        <td>{{ $txn->wallet_id }}</td>
                    </tr>
                    <tr>
                        <th>Amount</th>
                        <td class="{{ $txn->direction === 'CREDIT' ? 'text-success' : 'text-danger' }} fw-bold">
                            {{ number_format($txn->amount, 2) }} Bs
                        </td>
                    </tr>
                    <tr>
                        <th>Direction</th>
                        <td>{{ $txn->direction }}</td>
                    </tr>
                    @if($txn->reference_type)
                    <tr>
                        <th>Reference Type</th>
                        <td>{{ ucfirst($txn->reference_type) }}</td>
                    </tr>
                    @endif
                    @if($txn->reference_id)
                    <tr>
                        <th>Reference ID</th>
                        <td>{{ $txn->reference_id }}</td>
                    </tr>
                    @endif
                    <tr>
                        <th>Created By</th>
                        <td>{{ $txn->admin?->name ?? 'System' }}</td>
                    </tr>
                    <tr>
                        <th>Created At</th>
                        <td>{{ $txn->created_at->format('d M Y, H:i:s') }}</td>
                    </tr>
                </table>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                @if($txn->wallet_id)
                <a href="{{ route('wallets.show', $txn->wallet_id) }}" class="btn btn-primary">
                    <i class="fas fa-wallet me-1"></i> View Wallet
                </a>
                @endif
            </div>
        </div>
    </div>
</div>
@endforeach
@endsection

@section('js')
<script>
$(document).ready(function() {
    // Auto-submit filter form when date or select changes
    $('select[name="type"], select[name="direction"]').change(function() {
        $('#filterForm').submit();
    });

    // Clear filters confirmation
    @if(request()->anyFilled(['search', 'type', 'direction', 'date_from', 'date_to', 'min_amount', 'max_amount']))
    console.log('Active filters applied');
    @endif
});
</script>
@endsection
