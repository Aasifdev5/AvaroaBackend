@extends('layout.master')
@section('title', 'Admin Dashboard')

@section('css')
<style>
    .stat-card {
        background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
        border-radius: 16px;
        padding: 24px;
        border: 1px solid #334155;
        transition: all 0.3s;
        text-align: center;
    }
    .stat-card:hover {
        transform: translateY(-8px);
        box-shadow: 0 20px 40px rgba(0,0,0,0.6);
        border-color: #f59e0b;
    }
    .stat-value {
        font-size: 42px;
        font-weight: 800;
        background: linear-gradient(90deg, #f59e0b, #f97316);
        -webkit-background-clip: text;
        -webkit-text-fill-color: transparent;
    }
    .text-muted { color: #94a3b8 !important; }
    .chart-container {
        position: relative;
        height: 320px;
        background: #1e293b;
        border-radius: 16px;
        padding: 20px;
        border: 1px solid #334155;
    }
    .card-header {
        background: #0f172a;
        border-bottom: 1px solid #334155;
        color: #e2e8f0;
    }
</style>
@endsection

@section('main_content')
<div class="container-fluid">
    <div class="page-title mb-4">
        <div class="row">
            <div class="col-6">
                <h3>Admin Dashboard</h3>
            </div>
            <div class="col-6">
                <ol class="breadcrumb float-end">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
                    <li class="breadcrumb-item active">Dashboard</li>
                </ol>
            </div>
        </div>
    </div>
<div class="card border-primary mb-4">
    <div class="card-header bg-primary text-white">
        <i class="bi bi-whatsapp me-2"></i> WhatsApp Flow Simulator (Test Customer)
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('whatsapp.simulate') }}">
            @csrf

            <div class="mb-3">
                <label class="form-label">Customer phone (without +91)</label>
                <input type="text" name="phone" class="form-control" value="9876543210" required placeholder="9876543210">
            </div>

            <div class="mb-3">
                <label class="form-label">Message text</label>
                <textarea name="message" class="form-control" rows="3" required placeholder="I need a cargo from Indore to Bhopal">I need a cargo from Indore to Bhopal</textarea>
            </div>

            <div class="mb-3">
                <label class="form-label">Simulate location? (optional)</label>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="simulate_location" id="simulate_loc">
                    <label class="form-check-label" for="simulate_loc">Yes – send fake Indore location</label>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">
                <i class="bi bi-telegram"></i> Simulate Incoming Message
            </button>
        </form>

        @if (session('whatsapp_sim_result'))
            <div class="alert alert-info mt-3">
                <strong>Simulation result:</strong><br>
                {!! nl2br(e(session('whatsapp_sim_result'))) !!}
            </div>
        @endif
    </div>
</div>
    <div class="container-fluid dashboard-default">
        <!-- Stats Grid -->
        <div class="row g-4 mb-5">
            <div class="col-xl-4 col-md-6">
                <div class="stat-card">
                    <i class="fas fa-users fa-3x text-primary mb-3"></i>
                    <div class="stat-value">{{ $totalUsers }}</div>
                    <p class="text-muted mb-0">Total Users</p>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="stat-card">
                    <i class="fas fa-shopping-cart fa-3x text-info mb-3"></i>
                    <div class="stat-value">{{ $todayOrders }}</div>
                    <p class="text-muted mb-0">Today's Orders</p>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="stat-card">
                    <i class="fas fa-truck fa-3x text-success mb-3"></i>
                    <div class="stat-value">{{ $activeDeliveries }}</div>
                    <p class="text-muted mb-0">Active Deliveries</p>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="stat-card">
                    <i class="fas fa-tasks fa-3x text-warning mb-3"></i>
                    <div class="stat-value">{{ $pendingJobs }}</div>
                    <p class="text-muted mb-0">Pending Jobs</p>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="stat-card">
                    <i class="fas fa-ban fa-3x text-danger mb-3"></i>
                    <div class="stat-value">{{ $cancellations }}</div>
                    <p class="text-muted mb-0">Cancellations (Today)</p>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="stat-card">
                    <i class="fas fa-clock fa-3x text-purple mb-3"></i>
                    <div class="stat-value">{{ $slaPercentage }}%</div>
                    <p class="text-muted mb-0">SLA Compliance</p>
                </div>
            </div>
        </div>

        <!-- Charts Row -->
        <div class="row g-4 mb-5">
            <!-- Line Chart: Orders Trend -->
            <div class="col-xl-8">
                <div class="card bg-transparent border-0">
                    <div class="card-header">
                        <h5 class="mb-0">Orders Trend (Last 7 Days)</h5>
                    </div>
                    <div class="chart-container">
                        <canvas id="ordersChart"></canvas>
                    </div>
                </div>
            </div>

            <!-- Doughnut Chart: Delivery Status -->
            <div class="col-xl-4">
                <div class="card bg-transparent border-0">
                    <div class="card-header">
                        <h5 class="mb-0">Delivery Status</h5>
                    </div>
                    <div class="chart-container">
                        <canvas id="deliveryChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <div class="text-center text-muted mt-4">
            <small>All metrics & charts are using mock data for demo purposes</small>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
// Orders Trend - Line Chart
const ordersCtx = document.getElementById('ordersChart').getContext('2d');
new Chart(ordersCtx, {
    type: 'line',
    data: {
        labels: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
        datasets: [{
            label: 'Orders',
            data: [65, 59, 80, 81, 56, 95, 112],
            borderColor: '#f59e0b',
            backgroundColor: 'rgba(245, 158, 11, 0.15)',
            tension: 0.4,
            fill: true,
            pointBackgroundColor: '#f59e0b',
            pointBorderColor: '#fff',
            pointRadius: 5
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
            y: {
                beginAtZero: true,
                grid: { color: '#334155' },
                ticks: { color: '#94a3b8' }
            },
            x: {
                grid: { display: false },
                ticks: { color: '#94a3b8' }
            }
        }
    }
});

// Delivery Status - Doughnut Chart
const deliveryCtx = document.getElementById('deliveryChart').getContext('2d');
new Chart(deliveryCtx, {
    type: 'doughnut',
    data: {
        labels: ['Active', 'Completed', 'Delayed', 'Cancelled'],
        datasets: [{
            data: [{{ $activeDeliveries }}, 112, 18, {{ $cancellations }}],
            backgroundColor: [
                '#10b981',    // green - active
                '#3b82f6',    // blue - completed
                '#f59e0b',    // amber - delayed
                '#ef4444'     // red - cancelled
            ],
            borderWidth: 0,
            cutout: '65%'
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: {
                position: 'bottom',
                labels: { color: '#e2e8f0', font: { size: 14 } }
            }
        }
    }
});
</script>
@endsection
