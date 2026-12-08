<?php
session_start();
if (isset($_SESSION['user_id']) && isset($_SESSION['role'])) {
    $redirect = match ($_SESSION['role']) {
        'admin'   => 'admin_dashboard.php',
        'teacher' => 'teacher_dashboard.php',
        default   => 'student_dashboard.php',
    };
    header("Location: $redirect");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Welcome to ChronosExam - Smart Examination Platform</title>
    <!-- Bootstrap CSS & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/chronos-theme.css">
    <script>
        (function() {
            var t = localStorage.getItem('chronos_theme');
            if (t && t !== 'signature') {
                document.documentElement.setAttribute('data-theme', t);
            }
        })();
    </script>
    <style>
        html { scroll-behavior: smooth; }
    </style>
</head>
<body>

    <!-- NAVIGATION BAR -->
    <nav class="navbar navbar-expand-lg py-3 sticky-top border-bottom border-subtle">
        <div class="container">
            <!-- BRAND LOGO WITH LIVE-RUNNING ANIMATED SVG CLOCK -->
            <a class="d-flex align-items-center gap-3 text-decoration-none" href="index.php">
                <svg class="svg-clock-logo" viewBox="0 0 48 48">
                    <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                    <line class="svg-clock-hand-hour" id="navClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="navClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="navClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
                <div>
                    <h1 class="brand-text-title mb-0 d-flex align-items-center gap-1">
                        Chronos<span class="text-emerald">Exam</span>
                    </h1>
                    <p class="brand-text-sub mb-0">Smart Examination Engine</p>
                </div>
            </a>
            
            <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav mx-auto gap-2">
                    <li class="nav-item"><a class="nav-link" href="#home">Home</a></li>
                    <li class="nav-item"><a class="nav-link" href="#showcase">Features</a></li>
                    <li class="nav-item"><a class="nav-link" href="#workflow">Workflow</a></li>
                    <li class="nav-item"><a class="nav-link" href="#workspaces">Portals</a></li>
                    <li class="nav-item"><a class="nav-link" href="#instructions">Rules</a></li>
                </ul>

                <div class="d-flex align-items-center gap-3">
                    <!-- 3-WAY THEME SWITCHER DROPDOWN -->
                    <div class="dropdown theme-switcher-dropdown">
                        <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                            <span class="theme-label-text small fw-bold">Signature Emerald Green</span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                            <li>
                                <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-signature active" type="button" onclick="setTheme('signature')">
                                    <i class="bi bi-shield-fill-check text-emerald"></i> Signature Emerald Green
                                </button>
                            </li>
                            <li>
                                <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-light" type="button" onclick="setTheme('light')">
                                    <i class="bi bi-sun-fill text-warning"></i> Light Mode
                                </button>
                            </li>
                            <li>
                                <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-dark" type="button" onclick="setTheme('dark')">
                                    <i class="bi bi-moon-stars-fill text-info"></i> Dark Mode
                                </button>
                            </li>
                        </ul>
                    </div>

                    <a href="login.php" class="btn btn-emerald px-4 fw-bold shadow-sm">
                        <i class="bi bi-box-arrow-right me-1"></i> Sign In
                    </a>
                </div>
            </div>
        </div>
    </nav>

    <!-- HERO SECTION (Home) -->
    <section id="home" class="container mt-5 pt-3 min-vh-75">
        <div class="row align-items-center g-5">
            <div class="col-lg-6 pe-lg-4">
                <span class="badge bg-emerald mb-3 px-3 py-2 fs-6 shadow-sm"><i class="bi bi-cpu me-1"></i> Next-Gen Institutional Assessment</span>
                <h1 class="display-4 fw-extrabold mb-3 lh-sm">Master Your Examinations with ChronosExam.</h1>
                <p class="lead text-muted mb-4 fs-5">
                    An intelligent online examination platform featuring dynamic time-banking, background autosaving, voice-guided question creation, and real-time proctor telemetry.
                </p>
                <div class="d-flex flex-wrap gap-3">
                    <a href="login.php" class="btn btn-emerald btn-lg fw-bold shadow-sm px-4">
                        Choose Workspace <i class="bi bi-arrow-right ms-1"></i>
                    </a>
                </div>
            </div>
            
            <!-- MODERNIZED SaaS HERO IMAGE FRAME WITH GLASSMORPHISM -->
            <div class="col-lg-6 text-center mt-5 mt-lg-0">
                <div class="card card-modern p-0 shadow-lg border-emerald position-relative overflow-hidden rounded-4">
                    <!-- Browser Window Control Header -->
                    <div class="d-flex justify-content-between align-items-center px-4 py-3 border-bottom border-subtle" style="background: var(--card-header-bg);">
                        <div class="d-flex align-items-center gap-2">
                            <span class="rounded-circle d-inline-block" style="width:12px; height:12px; background-color:#ff5f56;"></span>
                            <span class="rounded-circle d-inline-block" style="width:12px; height:12px; background-color:#ffbd2e;"></span>
                            <span class="rounded-circle d-inline-block" style="width:12px; height:12px; background-color:#27c93f;"></span>
                            <span class="small fw-bold text-muted ms-2"><i class="bi bi-shield-check text-emerald me-1"></i> ChronosExam SaaS Engine v2.0</span>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-danger rounded-circle p-1 animate-pulse"></span>
                            <span class="fw-bold text-emerald small" style="font-size:0.75rem;"><i class="bi bi-broadcast me-1"></i> LIVE TELEMETRY</span>
                        </div>
                    </div>

                    <!-- Custom Project Hero Image -->
                    <div class="position-relative p-2" style="background: var(--card-bg);">
                        <img src="assets/exam-art.jpg" alt="ChronosExam SaaS Platform" class="img-fluid rounded-3 shadow-sm" style="max-height: 380px; width: 100%; object-fit: cover;">
                        
                        <!-- Floating SaaS Status Badge Overlays -->
                        <div class="position-absolute bottom-0 start-0 m-4 p-2.5 px-3 rounded-3 shadow-lg border backdrop-blur" style="background: rgba(11, 28, 25, 0.88); border-color: rgba(16, 185, 129, 0.4) !important;">
                            <div class="d-flex align-items-center gap-2 text-start">
                                <i class="bi bi-cpu-fill text-emerald fs-5"></i>
                                <div>
                                    <div class="fw-bold text-white small">AI Pacing & Telemetry Engine</div>
                                    <small class="text-emerald" style="font-size: 0.72rem;"><i class="bi bi-check-circle-fill me-1"></i> Real-time Proctoring Active</small>
                                </div>
                            </div>
                        </div>

                        <div class="position-absolute top-0 end-0 m-4 p-2.5 px-3 rounded-3 shadow-lg border" style="background: rgba(16, 185, 129, 0.95); color: #ffffff;">
                            <div class="fw-bold small"><i class="bi bi-clock-history me-1"></i> Time-Banking + Autosaver</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- RIGHT-TO-LEFT SLIDING FEATURE SHOWCASE MODULE -->
    <section id="showcase" class="py-5 my-4 bg-light bg-opacity-10 border-top border-bottom border-subtle">
        <div class="container text-center mb-4">
            <span class="workflow-tag">PLATFORM HIGHLIGHTS</span>
            <h2 class="workflow-heading mb-1">Engineered for Modern Institutions</h2>
        </div>

        <div class="feature-marquee-container">
            <div class="feature-marquee-track">
                <!-- Set 1 -->
                <div class="feature-marquee-card">
                    <div class="brand-badge bg-emerald text-white"><i class="bi bi-clock-history"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Dynamic Time-Banking</h6>
                        <small class="text-muted">Unused seconds roll over to tough questions</small>
                    </div>
                </div>

                <div class="feature-marquee-card">
                    <div class="brand-badge bg-primary text-white"><i class="bi bi-mic-fill"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Voice AI Question Bank</h6>
                        <small class="text-muted">Dictate questions & options via speech recognition</small>
                    </div>
                </div>

                <div class="feature-marquee-card">
                    <div class="brand-badge bg-info text-white"><i class="bi bi-broadcast"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Live Proctor Monitor</h6>
                        <small class="text-muted">Track candidate heartbeats & tab switching</small>
                    </div>
                </div>

                <div class="feature-marquee-card">
                    <div class="brand-badge bg-purple text-white" style="background:#8b5cf6!important;"><i class="bi bi-shield-lock-fill"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Master Visibility Switch</h6>
                        <small class="text-muted">Admins lock or release candidate scorecards</small>
                    </div>
                </div>

                <div class="feature-marquee-card">
                    <div class="brand-badge bg-success text-white"><i class="bi bi-cloud-arrow-up-fill"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Zero-Data Loss Autosave</h6>
                        <small class="text-muted">Instant background state synchronization</small>
                    </div>
                </div>

                <!-- Set 2 (Duplicate for continuous loop) -->
                <div class="feature-marquee-card">
                    <div class="brand-badge bg-emerald text-white"><i class="bi bi-clock-history"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Dynamic Time-Banking</h6>
                        <small class="text-muted">Unused seconds roll over to tough questions</small>
                    </div>
                </div>

                <div class="feature-marquee-card">
                    <div class="brand-badge bg-primary text-white"><i class="bi bi-mic-fill"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Voice AI Question Bank</h6>
                        <small class="text-muted">Dictate questions & options via speech recognition</small>
                    </div>
                </div>

                <div class="feature-marquee-card">
                    <div class="brand-badge bg-info text-white"><i class="bi bi-broadcast"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Live Proctor Monitor</h6>
                        <small class="text-muted">Track candidate heartbeats & tab switching</small>
                    </div>
                </div>

                <div class="feature-marquee-card">
                    <div class="brand-badge bg-purple text-white" style="background:#8b5cf6!important;"><i class="bi bi-shield-lock-fill"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Master Visibility Switch</h6>
                        <small class="text-muted">Admins lock or release candidate scorecards</small>
                    </div>
                </div>

                <div class="feature-marquee-card">
                    <div class="brand-badge bg-success text-white"><i class="bi bi-cloud-arrow-up-fill"></i></div>
                    <div>
                        <h6 class="fw-bold mb-0">Zero-Data Loss Autosave</h6>
                        <small class="text-muted">Instant background state synchronization</small>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- WORKFLOW SECTION -->
    <section id="workflow" class="container py-5">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <span class="workflow-tag">SIMPLE WORKFLOW</span>
                <h2 class="workflow-heading">From setup to results in three steps</h2>

                <div class="workflow-step">
                    <div class="workflow-num">01</div>
                    <h3 class="workflow-step-title">Create & Schedule</h3>
                    <p class="workflow-step-desc">Teachers configure exams, Voice/CSV questions, timing and access rules.</p>
                </div>

                <div class="workflow-step">
                    <div class="workflow-num">02</div>
                    <h3 class="workflow-step-title">Conduct & Proctor</h3>
                    <p class="workflow-step-desc">Students join securely with unique codes, answer questions with time-banking, while proctors monitor live.</p>
                </div>

                <div class="workflow-step border-bottom pb-4">
                    <div class="workflow-num">03</div>
                    <h3 class="workflow-step-title">Analyze & Advise</h3>
                    <p class="workflow-step-desc">Instant evaluations, printable scorecards, personalized AI advice, and post-exam feedback questionnaires.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- ROLE-BASED PORTALS -->
    <section id="workspaces" class="container py-5">
        <div class="text-center mb-5">
            <span class="workflow-tag">ROLE-BASED PORTAL</span>
            <h2 class="workflow-heading mb-2">Choose your workspace</h2>
            <p class="text-muted">Each role gets a focused dashboard and permissions designed for its responsibilities.</p>
        </div>

        <div class="row g-4 justify-content-center">
            <div class="col-md-4">
                <div class="card card-modern p-4 text-center h-100 hover-card">
                    <div class="avatar-circle mx-auto mb-3" style="width: 56px; height: 56px; font-size: 1.5rem; background: rgba(16, 185, 129, 0.1) !important; color: var(--accent-emerald) !important;">
                        <i class="bi bi-mortarboard-fill"></i>
                    </div>
                    <h4 class="fw-bold mb-2">Student Portal</h4>
                    <p class="text-muted small mb-4">Access published exams via one-click code, bank unused seconds, view performance charts, and receive study advice.</p>
                    <a href="login.php" class="btn btn-signin mt-auto">
                        Student Sign In <i class="bi bi-arrow-right"></i>
                    </a>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card card-modern p-4 text-center h-100 hover-card">
                    <div class="avatar-circle mx-auto mb-3" style="width: 56px; height: 56px; font-size: 1.5rem; background: rgba(14, 165, 233, 0.1) !important; color: #0ea5e9 !important;">
                        <i class="bi bi-easel2-fill"></i>
                    </div>
                    <h4 class="fw-bold mb-2">Teacher Workspace</h4>
                    <p class="text-muted small mb-4">Schedule exams, dictate voice questions, manage question banks, monitor candidates live, and inspect printable results.</p>
                    <a href="login.php" class="btn btn-signin mt-auto">
                        Teacher Sign In <i class="bi bi-arrow-right"></i>
                    </a>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card card-modern p-4 text-center h-100 hover-card">
                    <div class="avatar-circle mx-auto mb-3" style="width: 56px; height: 56px; font-size: 1.5rem; background: rgba(139, 92, 246, 0.1) !important; color: #8b5cf6 !important;">
                        <i class="bi bi-shield-lock-fill"></i>
                    </div>
                    <h4 class="fw-bold mb-2">Admin Gateway</h4>
                    <p class="text-muted small mb-4">Block or delete accounts instantly, manage master score releases, review submitted technical issues, and monitor live telemetry.</p>
                    <a href="login.php" class="btn btn-signin mt-auto">
                        Admin Sign In <i class="bi bi-arrow-right"></i>
                    </a>
                </div>
            </div>
        </div>
    </section>

    <!-- ABOUT SECTION & CLEAN WATERMARK -->
    <section id="about" class="container py-5 mt-4 border-top border-subtle">
        <div class="row justify-content-center text-center">
            <div class="col-md-8">
                <h2 class="fw-bold text-emerald mb-3">About The System</h2>
                <p class="lead text-muted mb-0">
                    Developed by the Department of Computer Applications, ChronosExam redefines institutional assessments. The architecture features dynamic "Time-Banking", voice-enabled input, zero-loss continuous autosaving, and master score visibility switches.
                </p>
            </div>
        </div>
    </section>

    <!-- INSTRUCTIONS SECTION -->
    <section id="instructions" class="container py-5 card card-modern shadow-sm my-4">
        <div class="card-body p-4 p-md-5">
            <h2 class="fw-bold text-emerald text-center mb-5">Rules & Instructions</h2>
            <div class="row px-md-3">
                <div class="col-md-6 mb-4">
                    <h4 class="fw-bold mb-3">⏱️ Time Management</h4>
                    <ul class="text-muted d-flex flex-column gap-2 ps-3">
                        <li><strong>Green Button:</strong> Answer quickly to bank extra time.</li>
                        <li><strong>Purple Button:</strong> Skip a question to forfeit its allocated time.</li>
                        <li><strong>Orange Button:</strong> Warning! Time for this question has expired.</li>
                    </ul>
                </div>
                <div class="col-md-6 mb-4">
                    <h4 class="fw-bold mb-3">🔒 Security Rules</h4>
                    <ul class="text-muted d-flex flex-column gap-2 ps-3">
                        <li>Do not switch browser tabs or minimize the window.</li>
                        <li>Ensure a stable internet connection before clicking start.</li>
                        <li>Do not use browser back/forward buttons during the test.</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- FOOTER WITH WATERMARK -->
    <footer class="py-4 text-center border-top border-subtle">
        <div class="container">
            <p class="mb-1 text-muted small">ChronosExam Intelligent Assessment Engine &copy; <?php echo date('Y'); ?>. All Rights Reserved.</p>
            <p class="mb-0 fw-bold text-emerald small"><i class="bi bi-award-fill me-1"></i> Developed by Mega Biju M</p>
        </div>
    </footer>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>

    <!-- Live SVG Clock Hands Sync Script -->
    <script>
        function syncNavClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('navClockHour');
            const mEl = document.getElementById('navClockMinute');
            const sEl = document.getElementById('navClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }

        syncNavClock();
        setInterval(syncNavClock, 1000);
    </script>
</body>
</html>