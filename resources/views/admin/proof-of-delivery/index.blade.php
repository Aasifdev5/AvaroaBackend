{{-- resources/views/admin/proof-of-delivery/index.blade.php --}}
@extends('layout.master')

@section('title', 'Proof of Delivery Management')

@section('css')
<style>
    .pod-card {
        transition: all 0.3s ease;
        border-left: 4px solid;
    }
    .pod-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 5px 20px rgba(0,0,0,0.1);
    }
    .pod-card.default { border-left-color: #3b82f6; }

    .photo-preview {
        width: 60px;
        height: 60px;
        object-fit: cover;
        border-radius: 8px;
        cursor: pointer;
        transition: transform 0.2s;
    }
    .photo-preview:hover {
        transform: scale(1.05);
    }

    .gallery-modal .modal-dialog {
        max-width: 90%;
        margin: 1.75rem auto;
    }
    .gallery-modal .modal-content {
        background: transparent;
        border: none;
    }
    .gallery-image {
        max-width: 100%;
        max-height: 80vh;
        margin: 0 auto;
        display: block;
        border-radius: 8px;
        box-shadow: 0 5px 30px rgba(0,0,0,0.3);
    }

    .status-badge {
        padding: 5px 12px;
        border-radius: 20px;
        font-size: 12px;
        font-weight: 500;
    }
    .status-completed {
        background: #d1fae5;
        color: #065f46;
    }

    .stats-card {
        transition: all 0.2s;
        border: none;
        border-radius: 15px;
    }
    .stats-card:hover {
        transform: translateY(-3px);
    }

    /* Per-element field-bound skeleton loaders (Bootstrap + daisyUI compatible) */
    .pod-page .sk-field {
        position: relative;
    }
    .pod-page .sk-field.is-loading .sk-target {
        visibility: hidden;
        opacity: 0;
    }
    .pod-page .sk-field .sk-target {
        position: relative;
        z-index: 1;
        transition: opacity 0.3s ease;
    }
    .pod-page .sk-field .sk-box {
        display: none;
        position: absolute;
        inset: 0;
        z-index: 2;
        border-radius: 8px;
        background-color: rgba(148, 163, 184, 0.22);
        background-image: linear-gradient(
            105deg,
            transparent 0%,
            transparent 40%,
            rgba(255, 255, 255, 0.45) 50%,
            transparent 60%,
            transparent 100%
        );
        background-size: 200% auto;
        background-repeat: no-repeat;
        background-position-x: -50%;
        will-change: background-position;
        animation: podFieldSweep 1.6s ease-in-out infinite;
        pointer-events: none;
    }
    .pod-page .sk-field.is-loading .sk-box {
        display: block;
    }
    .pod-page .stats-card .sk-field .sk-box {
        background-color: rgba(255, 255, 255, 0.22);
        background-image: linear-gradient(
            105deg,
            transparent 0%,
            transparent 40%,
            rgba(255, 255, 255, 0.48) 50%,
            transparent 60%,
            transparent 100%
        );
    }
    .pod-page .sk-pill-box {
        border-radius: 999px !important;
    }
    .pod-page .sk-avatar-wrap {
        width: 50px;
        height: 50px;
        flex-shrink: 0;
    }
    .pod-page .sk-avatar-box {
        border-radius: 999px !important;
    }
    .pod-page .sk-photo-wrap {
        width: 60px;
        height: 60px;
        flex-shrink: 0;
    }
    .pod-page .sk-metric-wrap {
        min-width: 96px;
        height: 36px;
    }
    .pod-page .sk-title-wrap {
        min-width: 210px;
        height: 32px;
    }
    .pod-page .sk-btn-wrap {
        display: inline-block;
        min-height: 38px;
    }
    .pod-page .sk-btn-sm-wrap {
        display: inline-block;
        min-height: 31px;
    }
    .pod-page .sk-input-wrap {
        min-height: 38px;
    }
    .pod-page .sk-line-wrap {
        display: inline-block;
        min-height: 18px;
    }
    @keyframes podFieldSweep {
        from { background-position: 150%; }
        to { background-position: -50%; }
    }
    @media (prefers-reduced-motion: reduce) {
        .pod-page .sk-field .sk-box {
            animation: none;
        }
    }
</style>
@endsection

@section('main_content')
<div class="page-content pod-page">
    <div class="container-fluid">

        {{-- Page Header --}}
        <div class="row mb-4">
            <div class="col-12">
                <div class="d-flex justify-content-between align-items-center">
                    <div class="sk-field sk-title-wrap is-loading">
                        <span class="sk-box" aria-hidden="true"></span>
                        <h3 class="mb-0 sk-target">Proof of Delivery</h3>
                    </div>
                    <div class="sk-field sk-btn-wrap is-loading">
                        <span class="sk-box" aria-hidden="true"></span>
                        <a href="{{ route('proof-of-delivery.export', request()->all()) }}"
                           class="btn btn-success me-2 sk-target">
                            <i class="fas fa-download"></i> Export CSV
                        </a>
                    </div>
                </div>
                <div class="sk-field sk-line-wrap is-loading mt-1" style="min-width: 240px;">
                    <span class="sk-box" aria-hidden="true"></span>
                    <p class="text-muted mb-0 sk-target">Manage and view all delivery proofs</p>
                </div>
            </div>
        </div>

        {{-- Stats Cards --}}
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="card stats-card bg-primary text-white">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="sk-field sk-line-wrap is-loading mb-1" style="min-width: 110px;">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <h6 class="mb-0 sk-target">Total Deliveries</h6>
                                </div>
                                <div class="sk-field sk-metric-wrap is-loading">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <h3 class="mb-0 sk-target">{{ number_format($stats['total']) }}</h3>
                                </div>
                            </div>
                            <div class="sk-field is-loading" style="width: 40px; height: 40px;">
                                <span class="sk-box" aria-hidden="true"></span>
                                <i class="fas fa-box fa-2x opacity-50 sk-target"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stats-card bg-info text-white">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="sk-field sk-line-wrap is-loading mb-1" style="min-width: 120px;">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <h6 class="mb-0 sk-target">Today's Deliveries</h6>
                                </div>
                                <div class="sk-field sk-metric-wrap is-loading">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <h3 class="mb-0 sk-target">{{ number_format($stats['today']) }}</h3>
                                </div>
                            </div>
                            <div class="sk-field is-loading" style="width: 40px; height: 40px;">
                                <span class="sk-box" aria-hidden="true"></span>
                                <i class="fas fa-calendar-day fa-2x opacity-50 sk-target"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stats-card bg-success text-white">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="sk-field sk-line-wrap is-loading mb-1" style="min-width: 90px;">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <h6 class="mb-0 sk-target">This Week</h6>
                                </div>
                                <div class="sk-field sk-metric-wrap is-loading">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <h3 class="mb-0 sk-target">{{ number_format($stats['this_week']) }}</h3>
                                </div>
                            </div>
                            <div class="sk-field is-loading" style="width: 40px; height: 40px;">
                                <span class="sk-box" aria-hidden="true"></span>
                                <i class="fas fa-chart-line fa-2x opacity-50 sk-target"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stats-card bg-warning text-white">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="sk-field sk-line-wrap is-loading mb-1" style="min-width: 95px;">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <h6 class="mb-0 sk-target">This Month</h6>
                                </div>
                                <div class="sk-field sk-metric-wrap is-loading">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <h3 class="mb-0 sk-target">{{ number_format($stats['this_month']) }}</h3>
                                </div>
                            </div>
                            <div class="sk-field is-loading" style="width: 40px; height: 40px;">
                                <span class="sk-box" aria-hidden="true"></span>
                                <i class="fas fa-calendar-alt fa-2x opacity-50 sk-target"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Filters --}}
        <div class="card mb-4">
            <div class="card-body">
                <form method="GET" class="row g-3">
                    <div class="col-md-3">
                        <div class="sk-field sk-input-wrap is-loading">
                            <span class="sk-box" aria-hidden="true"></span>
                            <input type="text" name="search" class="form-control sk-target"
                                   placeholder="Search by Trip ID, Driver, Customer, Receiver"
                                   value="{{ request('search') }}">
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="sk-field sk-input-wrap is-loading">
                            <span class="sk-box" aria-hidden="true"></span>
                            <input type="date" name="date_from" class="form-control sk-target"
                                   value="{{ request('date_from') }}" placeholder="Date From">
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="sk-field sk-input-wrap is-loading">
                            <span class="sk-box" aria-hidden="true"></span>
                            <input type="date" name="date_to" class="form-control sk-target"
                                   value="{{ request('date_to') }}" placeholder="Date To">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="sk-field sk-input-wrap is-loading">
                            <span class="sk-box" aria-hidden="true"></span>
                            <select name="driver_id" class="form-select sk-target">
                                <option value="">All Drivers</option>
                                @foreach($drivers as $driver)
                                    <option value="{{ $driver->id }}"
                                        {{ request('driver_id') == $driver->id ? 'selected' : '' }}>
                                        {{ $driver->user->name ?? 'Driver #'.$driver->id }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="sk-field sk-btn-wrap w-100 is-loading">
                            <span class="sk-box" aria-hidden="true"></span>
                            <button type="submit" class="btn btn-primary w-100 sk-target">
                                <i class="fas fa-search"></i> Filter
                            </button>
                        </div>
                    </div>
                    <div class="col-md-12">
                        <div class="sk-field sk-btn-sm-wrap is-loading">
                            <span class="sk-box" aria-hidden="true"></span>
                            <a href="{{ route('proof-of-delivery.index') }}" class="btn btn-secondary btn-sm sk-target">
                                <i class="fas fa-redo"></i> Reset Filters
                            </a>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        {{-- Proof of Deliveries List --}}
        <div class="card">
            <div class="card-header">
                <div class="sk-field sk-line-wrap is-loading" style="min-width: 150px;">
                    <span class="sk-box" aria-hidden="true"></span>
                    <h4 class="mb-0 sk-target">Delivery Proofs</h4>
                </div>
            </div>
            <div class="card-body">
                @forelse($proofOfDeliveries as $pod)
                <div class="pod-card default card mb-3">
                    <div class="card-body">
                        <div class="row align-items-center">
                            {{-- Driver Info --}}
                            <div class="col-md-3">
                                <div class="d-flex align-items-center">
                                    <div class="me-3">
                                        @if($pod->trip?->driver?->user?->profile_photo)
                                            <div class="sk-field sk-avatar-wrap is-loading">
                                                <span class="sk-box sk-avatar-box" aria-hidden="true"></span>
                                                <img src="{{ asset($pod->trip->driver->user->profile_photo) }}"
                                                     class="rounded-circle sk-target" width="50" height="50"
                                                     style="object-fit: cover;"
                                                     onload="finishPodField(this)"
                                                     onerror="finishPodField(this)">
                                            </div>
                                        @else
                                            <div class="sk-field sk-avatar-wrap is-loading">
                                                <span class="sk-box sk-avatar-box" aria-hidden="true"></span>
                                                <div class="bg-primary rounded-circle d-flex align-items-center justify-content-center text-white sk-target"
                                                     style="width: 50px; height: 50px;">
                                                    {{ strtoupper(substr($pod->trip?->driver?->user?->name ?? 'D', 0, 1)) }}
                                                </div>
                                            </div>
                                        @endif
                                    </div>
                                    <div>
                                        <div class="sk-field sk-line-wrap is-loading" style="min-width: 120px;">
                                            <span class="sk-box" aria-hidden="true"></span>
                                            <strong class="sk-target">{{ $pod->trip?->driver?->user?->name ?? 'N/A' }}</strong>
                                        </div>
                                        <br>
                                        <div class="sk-field sk-line-wrap is-loading mt-1" style="min-width: 80px;">
                                            <span class="sk-box" aria-hidden="true"></span>
                                            <small class="text-muted sk-target">Trip #{{ $pod->trip_id }}</small>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            {{-- Receiver Info --}}
                            <div class="col-md-2">
                                <div>
                                    <div class="sk-field sk-line-wrap is-loading" style="min-width: 110px;">
                                        <span class="sk-box" aria-hidden="true"></span>
                                        <span class="sk-target">
                                            <i class="fas fa-user-check text-success me-1"></i>
                                            <strong>{{ $pod->receiver_name }}</strong>
                                        </span>
                                    </div>
                                    <br>
                                    <div class="sk-field sk-line-wrap is-loading mt-1" style="min-width: 65px;">
                                        <span class="sk-box" aria-hidden="true"></span>
                                        <small class="text-muted sk-target">Receiver</small>
                                    </div>
                                </div>
                            </div>

                            {{-- Time & Location --}}
                            <div class="col-md-3">
                                <div>
                                    <div class="sk-field sk-line-wrap is-loading" style="min-width: 145px;">
                                        <span class="sk-box" aria-hidden="true"></span>
                                        <span class="sk-target">
                                            <i class="fas fa-clock text-info me-1"></i>
                                            <small>{{ $pod->formatted_timestamp }}</small>
                                        </span>
                                    </div>
                                    <br>
                                    <div class="sk-field sk-line-wrap is-loading mt-1" style="min-width: 135px;">
                                        <span class="sk-box" aria-hidden="true"></span>
                                        <span class="sk-target">
                                            @if($pod->geolocation_lat && $pod->geolocation_long)
                                                <i class="fas fa-map-marker-alt text-danger me-1"></i>
                                                <small class="text-muted">
                                                    {{ number_format($pod->geolocation_lat, 4) }},
                                                    {{ number_format($pod->geolocation_long, 4) }}
                                                </small>
                                            @else
                                                <small class="text-muted">No location data</small>
                                            @endif
                                        </span>
                                    </div>
                                </div>
                            </div>

                            {{-- Photos Preview --}}
                            <div class="col-md-2">
                                @php $photos = $pod->getAllPhotosAttribute(); @endphp
                                @if(count($photos) > 0)
                                    <div class="d-flex gap-1 align-items-center">
                                        <div class="sk-field sk-photo-wrap is-loading">
                                            <span class="sk-box" aria-hidden="true"></span>
                                            <img src="{{ asset($photos[0]) }}"
                                                 class="photo-preview sk-target"
                                                 alt="Delivery photo"
                                                 data-photo-url="{{ asset($photos[0]) }}"
                                                 onclick="showPhotoGallery({{ json_encode($photos) }}, 0)"
                                                 onload="finishPodField(this)"
                                                 onerror="finishPodField(this)">
                                        </div>
                                        @if(count($photos) > 1)
                                            <div class="sk-field is-loading" style="min-width: 34px; height: 22px;">
                                                <span class="sk-box sk-pill-box" aria-hidden="true"></span>
                                                <span class="badge bg-secondary align-self-center sk-target">
                                                    +{{ count($photos) - 1 }}
                                                </span>
                                            </div>
                                        @endif
                                    </div>
                                @else
                                    <div class="sk-field is-loading" style="min-width: 78px; height: 22px;">
                                        <span class="sk-box sk-pill-box" aria-hidden="true"></span>
                                        <span class="badge bg-secondary sk-target">No photos</span>
                                    </div>
                                @endif
                            </div>

                            {{-- Actions --}}
                            <div class="col-md-2 text-end">
                                <div class="sk-field sk-btn-sm-wrap is-loading">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <a href="{{ route('proof-of-delivery.show', $pod->id) }}"
                                       class="btn btn-sm btn-info sk-target">
                                        <i class="fas fa-eye"></i> View Details
                                    </a>
                                </div>
                                <div class="sk-field sk-btn-sm-wrap is-loading mt-1 mt-md-0">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <button class="btn btn-sm btn-danger delete-pod-btn sk-target"
                                            data-id="{{ $pod->id }}"
                                            data-trip="{{ $pod->trip_id }}">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </div>
                        </div>

                        {{-- Notes --}}
                        @if($pod->notes)
                        <div class="row mt-3">
                            <div class="col-12">
                                <div class="sk-field is-loading w-100">
                                    <span class="sk-box" aria-hidden="true"></span>
                                    <div class="alert alert-secondary mb-0 py-2 sk-target">
                                        <i class="fas fa-sticky-note me-1"></i>
                                        <strong>Notes:</strong> {{ $pod->notes }}
                                    </div>
                                </div>
                            </div>
                        </div>
                        @endif
                    </div>
                </div>
                @empty
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-inbox fa-3x mb-3"></i>
                    <h5>No proof of deliveries found</h5>
                    <p>Try adjusting your filters or check back later.</p>
                </div>
                @endforelse

                {{ $proofOfDeliveries->appends(request()->query())->links() }}
            </div>
        </div>
    </div>
</div>

{{-- Photo Gallery Modal --}}
<div class="modal fade gallery-modal" id="photoGalleryModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content bg-transparent">
            <div class="modal-body p-0">
                <button type="button" class="btn-close btn-close-white position-absolute top-0 end-0 m-3"
                        data-bs-dismiss="modal" style="z-index: 1050;"></button>
                <div id="galleryCarousel" class="carousel slide" data-bs-ride="carousel">
                    <div class="carousel-inner" id="galleryCarouselInner"></div>
                    <button class="carousel-control-prev" type="button" data-bs-target="#galleryCarousel" data-bs-slide="prev">
                        <span class="carousel-control-prev-icon" aria-hidden="true"></span>
                        <span class="visually-hidden">Previous</span>
                    </button>
                    <button class="carousel-control-next" type="button" data-bs-target="#galleryCarousel" data-bs-slide="next">
                        <span class="carousel-control-next-icon" aria-hidden="true"></span>
                        <span class="visually-hidden">Next</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function finishPodField(el) {
    const field = el && el.closest ? el.closest('.sk-field') : null;
    if (field) {
        field.classList.remove('is-loading');
    }
}

(function () {
    const freeze = new URLSearchParams(window.location.search).get('skeleton') === '1';
    if (freeze) return;

    function revealNonImageFields() {
        document.querySelectorAll('.pod-page .sk-field').forEach(function (field) {
            if (field.querySelector('img')) return;
            field.classList.remove('is-loading');
        });
    }

    function revealCompletedImages() {
        document.querySelectorAll('.pod-page .sk-field img').forEach(function (img) {
            if (img.complete) finishPodField(img);
        });
    }

    revealCompletedImages();

    window.addEventListener('load', function () {
        setTimeout(function () {
            revealNonImageFields();
            revealCompletedImages();
        }, 700);
    });

    setTimeout(function () {
        document.querySelectorAll('.pod-page .sk-field.is-loading').forEach(function (field) {
            field.classList.remove('is-loading');
        });
    }, 2500);
})();

function showPhotoGallery(photos, startIndex = 0) {
    const carouselInner = document.getElementById('galleryCarouselInner');
    carouselInner.innerHTML = '';

    photos.forEach((photo, index) => {
        const isActive = index === startIndex ? 'active' : '';
        const div = document.createElement('div');
        div.className = `carousel-item ${isActive}`;
        div.innerHTML = `<img src="${photo}" class="d-block gallery-image" alt="Delivery photo ${index + 1}">`;
        carouselInner.appendChild(div);
    });

    const modal = new bootstrap.Modal(document.getElementById('photoGalleryModal'));
    modal.show();
}

// Delete functionality
$(document).ready(function() {
    $('.delete-pod-btn').click(function() {
        const id = $(this).data('id');
        const tripId = $(this).data('trip');

        Swal.fire({
            title: 'Delete Proof of Delivery?',
            html: `Are you sure you want to delete the proof of delivery for Trip #${tripId}?<br><strong>This action cannot be undone.</strong>`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            cancelButtonColor: '#3085d6',
            confirmButtonText: 'Yes, delete it!',
            cancelButtonText: 'Cancel'
        }).then((result) => {
            if (result.isConfirmed) {
                Swal.fire({
                    title: 'Deleting...',
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });

                $.ajax({
                    url: `/admin/proof-of-delivery/${id}`,
                    method: 'DELETE',
                    headers: {'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')},
                    success: function(response) {
                        Swal.fire({
                            icon: 'success',
                            title: 'Deleted!',
                            text: response.message,
                            timer: 2000
                        }).then(() => location.reload());
                    },
                    error: function(xhr) {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error!',
                            text: xhr.responseJSON?.message || 'Failed to delete proof of delivery'
                        });
                    }
                });
            }
        });
    });
});
</script>
@endsection
