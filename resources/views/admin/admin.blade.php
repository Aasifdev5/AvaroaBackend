@extends('others.others_layout.master')

@section('title')
Inicio de Sesión de Administrador
@endsection

@section('others_content')
    @php
        $general_setting = \App\Models\Setting::pluck('option_value', 'option_key')->toArray();
        $rawLogo = $general_setting['app_logo'] ?? '';
        $cleanLogo = ltrim(preg_replace('#^public/#', '', trim((string) $rawLogo)), '/');
        $appLogoUrl = $cleanLogo !== '' ? asset($cleanLogo) : '';
    @endphp

    <style>
        .login-card .sk-field {
            position: relative;
        }

        .login-card .sk-field.is-loading .sk-target {
            visibility: hidden;
            opacity: 0;
        }

        .login-card .sk-field .sk-target {
            position: relative;
            z-index: 1;
            transition: opacity 0.35s ease;
        }

        .login-card .sk-field .sk-box {
            display: none;
            position: absolute;
            inset: 0;
            z-index: 2;
            border-radius: 8px;
            background-color: rgba(255, 255, 255, 0.09);
            background-image: linear-gradient(
                105deg,
                transparent 0%,
                transparent 40%,
                rgba(255, 255, 255, 0.24) 50%,
                transparent 60%,
                transparent 100%
            );
            background-size: 200% auto;
            background-repeat: no-repeat;
            background-position-x: -50%;
            will-change: background-position;
            animation: loginFieldSweep 1.8s ease-in-out infinite;
            pointer-events: none;
        }

        .login-card .sk-field.is-loading .sk-box {
            display: block;
        }

        .login-card .sk-logo-wrap {
            width: 200px;
            height: 200px;
            margin: 0 auto;
        }

        .login-card .sk-logo-box {
            border-radius: 12px;
        }

        .login-card .sk-logo-img {
            width: 200px;
            height: 200px;
            object-fit: contain;
            display: block;
        }

        .login-card .sk-label-wrap {
            display: inline-block;
            margin-bottom: 0.5rem;
        }

        .login-card .sk-label-wrap.is-loading .sk-target {
            visibility: hidden;
        }

        .login-card .sk-label-wrap .sk-box {
            height: 14px;
            min-width: 110px;
            border-radius: 6px;
        }

        @keyframes loginFieldSweep {
            from { background-position: 150%; }
            to { background-position: -50%; }
        }

        @media (prefers-reduced-motion: reduce) {
            .login-card .sk-field .sk-box {
                animation: none;
            }
        }
    </style>

    <div class="container-fluid p-0">
        <div class="row m-0">
            <div class="col-12 p-0">
                <div class="login-card" style="background: #10101C;">
                    <div>
                        <div class="login-main" style="background: #10101C;">
                            <form class="theme-form" action="{{ url('admin/log') }}" method="post">
                                @if (Session::has('success'))
                                    <div class="alert alert-success">
                                        <p class="text-dark">{{ Session::get('success') }}</p>
                                    </div>
                                @endif
                                @if (Session::has('fail'))
                                    <div class="alert alert-danger">
                                        <p class="text-dark">{{ Session::get('fail') }}</p>
                                    </div>
                                @endif

                                @csrf

                                <!-- Logo skeleton bound directly to the <img> -->
                                <div class="col-md-12 text-center mb-3">
                                    <div class="sk-field sk-logo-wrap is-loading d-inline-block">
                                        <span class="sk-box sk-logo-box" aria-hidden="true"></span>
                                        <a href="{{ url('/') }}" class="sk-target d-block w-100 h-100">
                                            <img
                                                id="adminLoginLogo"
                                                src="{{ $appLogoUrl }}"
                                                width="200"
                                                height="200"
                                                class="sk-logo-img"
                                                alt="Logo"
                                                onload="finishFieldSkeleton(this)"
                                                onerror="handleLogoError(this)"
                                            >
                                        </a>
                                    </div>
                                </div>

                                <!-- Email field skeleton bound to its own label & input -->
                                <div class="form-group">
                                    <div class="sk-field sk-label-wrap is-loading">
                                        <span class="sk-box" aria-hidden="true"></span>
                                        <label class="col-form-label sk-target m-0">Email Address</label>
                                    </div>
                                    <div class="sk-field is-loading">
                                        <span class="sk-box" aria-hidden="true"></span>
                                        <input class="form-control sk-target" type="email" name="email" placeholder="Test@gmail.com">
                                    </div>
                                    <p class="text-danger" style="color: red">
                                        @error('email')
                                            {{ $message }}
                                        @enderror
                                    </p>
                                </div>

                                <!-- Password field skeleton bound to its own label & input -->
                                <div class="form-group">
                                    <div class="sk-field sk-label-wrap is-loading">
                                        <span class="sk-box" aria-hidden="true"></span>
                                        <label class="col-form-label sk-target m-0">Password</label>
                                    </div>
                                    <div class="sk-field is-loading">
                                        <span class="sk-box" aria-hidden="true"></span>
                                        <div class="form-input position-relative sk-target">
                                            <input
                                                class="form-control"
                                                type="password"
                                                name="password"
                                                placeholder="*********"
                                                id="password"
                                            >
                                            <div class="show-hide" onclick="togglePassword()">
                                                <i class="fa fa-eye" id="togglePasswordIcon"></i>
                                            </div>
                                        </div>
                                    </div>
                                    <p class="text-danger">
                                        @error('password')
                                            {{ $message }}
                                        @enderror
                                    </p>
                                </div>

                                <!-- Forgot link + Submit button skeletons bound to their real elements -->
                                <div class="form-group mb-0">
                                    <div class="d-flex justify-content-end mb-3">
                                        <div class="sk-field sk-label-wrap is-loading m-0">
                                            <span class="sk-box" aria-hidden="true"></span>
                                            <a class="link sk-target" style="position: sticky;" href="{{ route('forget_password') }}">Forgot password?</a>
                                        </div>
                                    </div>
                                    <div class="text-end mt-3">
                                        <div class="sk-field is-loading w-100">
                                            <span class="sk-box" aria-hidden="true"></span>
                                            <button class="btn btn-primary btn-block w-100 sk-target" type="submit">Sign in</button>
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('others_script')
    <script>
        function finishFieldSkeleton(el) {
            const field = el && el.closest ? el.closest('.sk-field') : null;
            if (field) {
                field.classList.remove('is-loading');
            }
        }

        function handleLogoError(img) {
            if (!img) return;
            if (!img.dataset.fallbackTried) {
                img.dataset.fallbackTried = '1';
                img.src = "{{ asset('assets/images/logo/logo.png') }}";
                return;
            }
            img.style.display = 'none';
            finishFieldSkeleton(img);
        }

        (function () {
            const freeze = new URLSearchParams(window.location.search).get('skeleton') === '1';
            if (freeze) return;

            function clearNonImageFields() {
                document.querySelectorAll('.login-card .sk-field').forEach(function (field) {
                    if (field.querySelector('img')) return;
                    field.classList.remove('is-loading');
                });
            }

            const logoImg = document.getElementById('adminLoginLogo');
            if (logoImg && logoImg.complete && logoImg.naturalWidth > 0) {
                finishFieldSkeleton(logoImg);
            }

            window.addEventListener('load', function () {
                setTimeout(function () {
                    clearNonImageFields();
                    if (logoImg) finishFieldSkeleton(logoImg);
                }, 700);
            });

            setTimeout(function () {
                clearNonImageFields();
                if (logoImg) finishFieldSkeleton(logoImg);
            }, 2500);
        })();

        function togglePassword() {
            const passwordInput = document.getElementById("password");
            const toggleIcon = document.getElementById("togglePasswordIcon");
            const isPasswordHidden = passwordInput.type === "password";

            if (isPasswordHidden) {
                passwordInput.type = "text";
                toggleIcon.classList.remove("fa-eye");
                toggleIcon.classList.add("fa-eye-slash");
            } else {
                passwordInput.type = "password";
                toggleIcon.classList.remove("fa-eye-slash");
                toggleIcon.classList.add("fa-eye");
            }
        }
    </script>
@endsection
