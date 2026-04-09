@extends('layout.master')

@section('title', 'Wallet Details')

@section('css')
<style>
    .info-card {
        background: white;
        border-radius: 15px;
        padding: 20px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.05);
        margin-bottom: 20px;
    }
    .driver-avatar {
        width: 80px;
        height: 80px;
        border-radius: 50%;
        object-fit: cover;
    }
    .driver-avatar-placeholder {
        width: 80px;
        height: 80px;
        border-radius: 50%;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        display: flex;
        align-items: center;
        justify-content: center;
        color: white;
        font-size: 2rem;
        font-weight: bold;
    }
    .balance-large {
        font-size: 3rem;
        font-weight: 700;
    }
    .transaction-credit { color: #10b981; }
    .transaction-debit { color: #ef4444; }
</style>
@endsection

@section('main_content')
<div class="page-content">
    <div class="container-fluid">

        <div class="row mb-4">
            <div class="col-12">
                <a href="{{ route('wallets.index') }}" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Back to Wallets
                </a>
            </div>
        </div>

        <div class="row">
            {{-- Driver Info --}}
            <div class="col-md-4">
                <div class="info-card">
                    <h5 class="mb-3">Driver Information</h5>
                    <div class="text-center mb-3">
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
                    <h5 class="text-center">{{ $wallet->driver?->user?->name ?? 'N/A' }}</h5>
                    <p class="text-center text-muted">Driver ID: {{ $wallet->driver_id }}</p>

                    <hr>

                    <div class="mb-3">
                        <label class="text-muted">Email</label>
                        <p>{{ $wallet->driver?->user?->email ?? 'N/A' }}</p>
                    </div>

                    <div class="mb-3">
                        <label class="text-muted">Phone</label>
                        <p>{{ $wallet->driver?->user?->phone ?? 'N/A' }}</p>
                    </div>

                    <div class="mb-3">
                        <label class="text-muted">Member Since</label>
                        <p>{{ $wallet->created_at->format('d M Y') }}</p>
                    </div>
                </div>
            </div>

            {{-- Wallet Info --}}
            <div class="col-md-8">
                <div class="info-card">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5 class="mb-0">Wallet Balance</h5>
                        <div>
                            @if($wallet->is_blocked)
                                <span class="badge bg-danger px-3 py-2">Blocked</span>
                            @else
                                <span class="badge bg-success px-3 py-2">Active</span>
                            @endif
                        </div>
                    </div>

                    <div class="text-center mb-4">
                        <span class="balance-large {{ $wallet->balance >= 0 ? 'text-success' : 'text-danger' }}">
                            {{ number_format($wallet->balance, 2) }} Bs
                        </span>
                    </div>

                    @if($wallet->is_blocked && $wallet->blocked_reason)
                        <div class="alert alert-warning">
                            <strong>Block Reason:</strong> {{ $wallet->blocked_reason }}
                            <br>
                            <small>Blocked on: {{ $wallet->blocked_at?->format('d M Y H:i') }}</small>
                        </div>
                    @endif

                    <hr>

                    <div class="row">
                        <div class="col-md-4">
                            <div class="text-center">
                                <h6 class="text-muted">Total Credits</h6>
                                <h4 class="text-success">+{{ number_format($stats['total_credits'], 2) }} Bs</h4>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-center">
                                <h6 class="text-muted">Total Debits</h6>
                                <h4 class="text-danger">-{{ number_format($stats['total_debits'], 2) }} Bs</h4>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-center">
                                <h6 class="text-muted">Transactions</h6>
                                <h4>{{ $stats['topup_count'] + $stats['commission_count'] + $stats['adjustment_count'] }}</h4>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 d-flex gap-2">
                        <button class="btn btn-warning adjust-balance-btn"
                                data-id="{{ $wallet->id }}"
                                data-driver="{{ $wallet->driver?->user?->name }}"
                                data-balance="{{ $wallet->balance }}">
                            <i class="fas fa-sliders-h"></i> Adjust Balance
                        </button>
                        <button class="btn {{ $wallet->is_blocked ? 'btn-success' : 'btn-danger' }} toggle-block-btn"
                                data-id="{{ $wallet->id }}"
                                data-status="{{ $wallet->is_blocked }}">
                            <i class="fas {{ $wallet->is_blocked ? 'fa-unlock' : 'fa-ban' }}"></i>
                            {{ $wallet->is_blocked ? 'Unblock Wallet' : 'Block Wallet' }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        {{-- Transactions --}}
        <div class="card mt-4">
            <div class="card-header">
                <h5 class="mb-0">Recent Transactions</h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Type</th>
                                <th>Amount</th>
                                <th>Direction</th>
                                <th>Reference</th>
                                <th>Admin</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($transactions as $txn)
                            <tr>
                                <td>#{{ $txn->id }}</td>
                                <td>
                                    <span class="badge bg-info">{{ ucfirst(str_replace('_', ' ', $txn->type)) }}</span>
                                </td>
                                <td>{{ number_format($txn->amount, 2) }} Bs</td>
                                <td>
                                    <span class="{{ $txn->direction === 'CREDIT' ? 'transaction-credit' : 'transaction-debit' }}">
                                        {{ $txn->direction }}
                                    </span>
                                </td>
                                <td>{{ $txn->reference_id ?? '—' }}</td>
                                <td>{{ $txn->admin?->name ?? '—' }}</td>
                                <td>{{ $txn->created_at->format('d M Y H:i') }}</td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="7" class="text-center py-4 text-muted">
                                    No transactions found
                                </td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $transactions->links() }}
            </div>
        </div>

    </div>
</div>

{{-- Include the modals from index.blade.php --}}
@include('admin.wallets._modals')

@endsection

@section('js')
@include('admin.wallets._scripts')
@endsection
