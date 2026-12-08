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
    <title>ChronosExam - Role-Based Portal</title>
    <!-- Bootstrap CSS & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <!-- Chronos SaaS Theme -->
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
        .login-wrapper {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
        }
        .portal-container {
            max-width: 1140px;
        }
        .portal-card {
            background-color: var(--card-bg) !important;
            border: 1px solid var(--card-border) !important;
            border-radius: 20px !important;
            padding: 24px;
            box-shadow: var(--shadow-lg);
        }
        .form-floating-custom label {
            color: var(--text-muted);
            font-size: 0.85rem;
            font-weight: 600;
            margin-bottom: 6px;
            display: block;
        }
        .portal-input {
            background-color: var(--input-bg) !important;
            border: 1px solid var(--input-border) !important;
            color: var(--text-main) !important;
            border-radius: 10px !important;
            padding: 12px 16px !important;
            font-size: 0.95rem;
            width: 100%;
            transition: border-color 0.2s, box-shadow 0.2s, transform 0.2s;
        }
        .portal-input:focus {
            border-color: var(--accent-emerald) !important;
            outline: none;
            box-shadow: 0 0 0 3px var(--accent-emerald-subtle) !important;
        }
    </style>
</head>
<body>

    <div class="login-wrapper">

        <!-- BRAND HEADER WITH ANIMATED SVG CLOCK & THEME SWITCHER -->
        <header class="py-3 px-3 px-md-4 border-bottom border-subtle">
            <div class="container portal-container d-flex justify-content-between align-items-center">
                <a href="index.php" class="d-flex align-items-center gap-3 text-decoration-none">
                    <svg class="svg-clock-logo" viewBox="0 0 48 48">
                        <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                        <line class="svg-clock-hand-hour" id="loginClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                        <line class="svg-clock-hand-minute" id="loginClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                        <line class="svg-clock-hand-second" id="loginClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                        <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                    </svg>
                    <div>
                        <h1 class="brand-text-title mb-0 d-flex align-items-center gap-1">
                            Chronos<span class="text-emerald">Exam</span>
                        </h1>
                        <p class="brand-text-sub mb-0">Smart Examination Platform</p>
                    </div>
                </a>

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
                </div>
            </div>
        </header>

        <!-- MAIN HERO CONTENT & WORKSPACE LOGIN -->
        <main class="container portal-container my-auto py-4 py-lg-5">
            <div class="row align-items-center g-5">
                
                <!-- LEFT COLUMN: WORKFLOW HIGHLIGHTS -->
                <div class="col-lg-6 pe-lg-4">
                    <span class="workflow-tag">SIMPLE WORKFLOW</span>
                    <h2 class="workflow-heading">From setup to results in three steps</h2>

                    <div class="workflow-step">
                        <div class="workflow-num">01</div>
                        <h3 class="workflow-step-title">Create</h3>
                        <p class="workflow-step-desc">Teachers configure exams, questions, timing and access rules.</p>
                    </div>

                    <div class="workflow-step">
                        <div class="workflow-num">02</div>
                        <h3 class="workflow-step-title">Conduct</h3>
                        <p class="workflow-step-desc">Students join securely, answer questions and track time.</p>
                    </div>

                    <div class="workflow-step border-bottom pb-4">
                        <div class="workflow-num">03</div>
                        <h3 class="workflow-step-title">Analyze</h3>
                        <p class="workflow-step-desc">Results, reports and performance analytics are available instantly.</p>
                    </div>

                    <!-- ADMIN ISSUE SUPPORT BANNER BOX -->
                    <div class="p-3 rounded-4 bg-emerald bg-opacity-10 border border-emerald border-opacity-25 mt-4 d-flex align-items-center justify-content-between gap-3 shadow-sm">
                        <div>
                            <h6 class="fw-bold text-emerald mb-1"><i class="bi bi-headset me-2"></i>Having Technical or Password Issues?</h6>
                            <p class="small text-muted mb-0">Submit a direct request to system administrators for fast recovery.</p>
                        </div>
                        <button type="button" class="btn btn-sm btn-emerald fw-bold text-nowrap px-3" data-bs-toggle="modal" data-bs-target="#adminIssueModal">
                            <i class="bi bi-send-fill me-1"></i> Report Issue
                        </button>
                    </div>
                </div>

                <!-- RIGHT COLUMN: ROLE-BASED PORTAL LOGIN CARD -->
                <div class="col-lg-6">
                    <div class="mb-4">
                        <span class="workflow-tag">ROLE-BASED PORTAL</span>
                        <h2 class="workflow-heading mb-2">Choose your workspace</h2>
                        <p class="text-muted mb-0">Each role gets a focused dashboard and permissions designed for its responsibilities.</p>
                    </div>

                    <div class="portal-card">
                        
                        <!-- Role Selection Segmented Pills -->
                        <div class="role-pills-container" role="tablist">
                            <button class="nav-link active" id="pills-student-tab" data-bs-toggle="pill" data-bs-target="#student-pane" type="button" role="tab">Student</button>
                            <button class="nav-link" id="pills-teacher-tab" data-bs-toggle="pill" data-bs-target="#teacher-pane" type="button" role="tab">Teacher</button>
                            <button class="nav-link" id="pills-admin-tab" data-bs-toggle="pill" data-bs-target="#admin-pane" type="button" role="tab">Admin</button>
                        </div>

                        <div class="tab-content" id="loginTabsContent">
                            
                            <!-- STUDENT LOGIN TAB -->
                            <div class="tab-pane fade show active" id="student-pane" role="tabpanel">
                                <div class="mb-3">
                                    <h4 class="fw-bold mb-1">Student Login</h4>
                                    <p class="text-muted small mb-0">Student portal — enter credentials to access assigned tests.</p>
                                </div>

                                <form id="studentForm" autocomplete="off" onsubmit="event.preventDefault(); loginAjax('student');">
                                    <input type="hidden" id="studentRole" value="student">
                                    
                                    <div class="form-floating-custom mb-3">
                                        <label for="studentUsername">Register Number</label>
                                        <input type="text" class="portal-input" id="studentUsername" name="chronos_student_user" autocomplete="off" placeholder="Your Register Number (not your name)" required>
                                    </div>
                                    
                                    <div class="form-floating-custom mb-3">
                                        <label for="studentPassword">Password</label>
                                        <div class="position-relative">
                                            <input type="password" class="portal-input pe-5" id="studentPassword" name="chronos_student_pass" autocomplete="new-password" placeholder="Enter password" required>
                                            <button type="button" class="btn btn-link position-absolute end-0 top-50 translate-middle-y text-muted px-3 border-0 text-decoration-none" onclick="togglePasswordVisibility('studentPassword', this)">
                                                <i class="bi bi-eye-slash-fill"></i>
                                            </button>
                                        </div>
                                    </div>

                                    <div class="d-flex justify-content-between align-items-center mb-4">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="studentRemember">
                                            <label class="form-check-label text-muted small" for="studentRemember">Remember me</label>
                                        </div>
                                        <a href="javascript:void(0)" data-bs-toggle="modal" data-bs-target="#adminIssueModal" class="small text-emerald text-decoration-none fw-semibold">Forgot password / Report Issue</a>
                                    </div>

                                    <button type="submit" id="studentSubmitBtn" class="btn-signin mb-3">
                                        Sign in <i class="bi bi-arrow-right"></i>
                                    </button>
                                </form>
                            </div>

                            <!-- TEACHER LOGIN TAB -->
                            <div class="tab-pane fade" id="teacher-pane" role="tabpanel">
                                <div class="mb-3">
                                    <h4 class="fw-bold mb-1">Teacher Login</h4>
                                    <p class="text-muted small mb-0">Educator portal — manage questions, exams, and live student activity.</p>
                                </div>

                                <form id="teacherForm" autocomplete="off" onsubmit="event.preventDefault(); loginAjax('teacher');">
                                    <input type="hidden" id="teacherRole" value="teacher">
                                    
                                    <div class="form-floating-custom mb-3">
                                        <label for="teacherUsername">Username / ID</label>
                                        <input type="text" class="portal-input" id="teacherUsername" name="chronos_teacher_user" autocomplete="off" placeholder="e.g. staff_id" required>
                                    </div>
                                    
                                    <div class="form-floating-custom mb-3">
                                        <label for="teacherPassword">Password</label>
                                        <div class="position-relative">
                                            <input type="password" class="portal-input pe-5" id="teacherPassword" name="chronos_teacher_pass" autocomplete="new-password" placeholder="Enter password" required>
                                            <button type="button" class="btn btn-link position-absolute end-0 top-50 translate-middle-y text-muted px-3 border-0 text-decoration-none" onclick="togglePasswordVisibility('teacherPassword', this)">
                                                <i class="bi bi-eye-slash-fill"></i>
                                            </button>
                                        </div>
                                    </div>

                                    <div class="d-flex justify-content-between align-items-center mb-4">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="teacherRemember">
                                            <label class="form-check-label text-muted small" for="teacherRemember">Remember me</label>
                                        </div>
                                        <a href="javascript:void(0)" data-bs-toggle="modal" data-bs-target="#adminIssueModal" class="small text-emerald text-decoration-none fw-semibold">Forgot password / Report Issue</a>
                                    </div>

                                    <button type="submit" id="teacherSubmitBtn" class="btn-signin mb-3">
                                        Sign in <i class="bi bi-arrow-right"></i>
                                    </button>
                                </form>
                            </div>

                            <!-- ADMIN LOGIN TAB -->
                            <div class="tab-pane fade" id="admin-pane" role="tabpanel">
                                <div class="mb-3">
                                    <h4 class="fw-bold mb-1">Admin Login</h4>
                                    <p class="text-muted small mb-0">System gateway — configure institution settings, teachers, and security.</p>
                                </div>

                                <form id="adminForm" autocomplete="off" onsubmit="event.preventDefault(); loginAjax('admin');">
                                    <input type="hidden" id="adminRole" value="admin">
                                    
                                    <div class="form-floating-custom mb-3">
                                        <label for="adminUsername">Username / ID</label>
                                        <input type="text" class="portal-input" id="adminUsername" name="chronos_admin_user" autocomplete="off" placeholder="e.g. admin" required>
                                    </div>
                                    
                                    <div class="form-floating-custom mb-3">
                                        <label for="adminPassword">Password</label>
                                        <div class="position-relative">
                                            <input type="password" class="portal-input pe-5" id="adminPassword" name="chronos_admin_pass" autocomplete="new-password" placeholder="Enter password" required>
                                            <button type="button" class="btn btn-link position-absolute end-0 top-50 translate-middle-y text-muted px-3 border-0 text-decoration-none" onclick="togglePasswordVisibility('adminPassword', this)">
                                                <i class="bi bi-eye-slash-fill"></i>
                                            </button>
                                        </div>
                                    </div>

                                    <div class="d-flex justify-content-between align-items-center mb-4">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="adminRemember">
                                            <label class="form-check-label text-muted small" for="adminRemember">Remember me</label>
                                        </div>
                                        <a href="javascript:void(0)" data-bs-toggle="modal" data-bs-target="#adminIssueModal" class="small text-emerald text-decoration-none fw-semibold">Forgot password / Report Issue</a>
                                    </div>

                                    <button type="submit" id="adminSubmitBtn" class="btn-signin mb-3">
                                        Sign in <i class="bi bi-arrow-right"></i>
                                    </button>
                                </form>
                            </div>

                        </div>
                    </div>
                </div>

            </div>
        </main>

        <footer class="py-3 text-center small text-muted border-top border-subtle">
            ChronosExam Intelligent Assessment Engine &copy; <?php echo date('Y'); ?>. All Rights Reserved. • <strong class="text-emerald">Developed by Mega Biju M</strong>
        </footer>
    </div>

    <!-- ADMIN ISSUE REQUEST SUPPORT FORM MODAL -->
    <div class="modal fade" id="adminIssueModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header border-0 pb-0 px-4 pt-4">
                    <h5 class="fw-bold mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-headset text-emerald"></i> Admin Issue & Support Request
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form id="issueForm" action="submit_issue.php" method="POST" onsubmit="event.preventDefault(); submitAdminIssue();">
                    <div class="modal-body p-4">
                        <p class="text-muted small mb-3">Submit your account, password, or technical issue directly to system administrators for resolution.</p>
                        
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Full Name</label>
                            <input type="text" id="issueFullName" class="form-control" placeholder="Your full name" required>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Reg No / Staff ID / Email</label>
                            <input type="text" id="issueIdentifier" class="form-control" placeholder="e.g. 24UBCAU29 or staff_101" required>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label small fw-bold text-uppercase">Your Role</label>
                                <select id="issueRole" class="form-select">
                                    <option value="student">Student</option>
                                    <option value="teacher">Teacher / Staff</option>
                                    <option value="other">Other</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label small fw-bold text-uppercase">Issue Type</label>
                                <select id="issueType" class="form-select">
                                    <option value="Forgot Password">Forgot Password</option>
                                    <option value="Account Locked">Account Locked</option>
                                    <option value="Technical Error">Technical Glitch</option>
                                    <option value="Exam Access Error">Exam Access Error</option>
                                    <option value="Other">Other Query</option>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Details & Message</label>
                            <textarea id="issueDescription" class="form-control" rows="3" placeholder="Describe the issue you are experiencing..." required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer border-0 px-4 pb-4">
                        <button type="button" class="btn btn-outline-secondary px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" id="submitIssueBtn" class="btn btn-emerald px-4 fw-bold shadow-sm">
                            <i class="bi bi-send-fill me-1"></i> Submit Request
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>

    <script>
        function togglePasswordVisibility(inputId, btn) {
            const field = document.getElementById(inputId);
            const icon = btn.querySelector('i');
            if (field.type === 'password') {
                field.type = 'text';
                icon.className = 'bi bi-eye-fill text-emerald';
            } else {
                field.type = 'password';
                icon.className = 'bi bi-eye-slash-fill';
            }
        }

        // Browsers (Edge/Chrome) restore a saved login into these fields. Clear anything the user did not type.
        (function () {
            var touched = {};
            ['student', 'teacher', 'admin'].forEach(function (r) {
                ['Username', 'Password'].forEach(function (f) {
                    var el = document.getElementById(r + f);
                    if (el) { el.addEventListener('input', function () { touched[r + f] = true; }); }
                });
            });
            function wipe() {
                ['student', 'teacher', 'admin'].forEach(function (r) {
                    ['Username', 'Password'].forEach(function (f) {
                        var el = document.getElementById(r + f);
                        if (el && !touched[r + f]) { el.value = ''; }
                    });
                });
            }
            window.addEventListener('pageshow', function () { wipe(); setTimeout(wipe, 120); setTimeout(wipe, 600); });
        })();

        function fillCredentials(role, user, pass) {
            document.getElementById(role + 'Username').value = user;
            document.getElementById(role + 'Password').value = pass;
        }

        function loginAjax(userType) {
            const btn = document.getElementById(userType + 'SubmitBtn');
            const originalText = btn.innerHTML;
            const usernameInput = document.getElementById(userType + 'Username').value.trim();
            const passwordInput = document.getElementById(userType + 'Password').value;
            const roleInput = document.getElementById(userType + 'Role').value;

            if(!usernameInput || !passwordInput) {
                alert("Please fill in both Username and Password.");
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Authenticating...';

            const formData = new FormData();
            formData.append('username', usernameInput);
            formData.append('password', passwordInput);
            formData.append('role', roleInput);

            fetch('login_process.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if(data.status === 'success') {
                    btn.innerHTML = '<i class="bi bi-check-circle-fill me-2"></i> Verified! Redirecting...';
                    window.location.href = data.redirect;
                } else {
                    btn.disabled = false;
                    btn.innerHTML = originalText;
                    alert(data.message || 'Login failed. Please check your credentials.');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                btn.disabled = false;
                btn.innerHTML = originalText;
                alert("A network error occurred. Please check your connection.");
            });
        }

        function submitAdminIssue() {
            const btn = document.getElementById('submitIssueBtn');
            const originalText = btn.innerHTML;
            
            const name = document.getElementById('issueFullName').value.trim();
            const ident = document.getElementById('issueIdentifier').value.trim();
            const role = document.getElementById('issueRole').value;
            const type = document.getElementById('issueType').value;
            const desc = document.getElementById('issueDescription').value.trim();

            if (!name || !ident || !desc) {
                alert('Please fill in all required fields.');
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Submitting...';

            const formData = new FormData();
            formData.append('full_name', name);
            formData.append('name', name);
            formData.append('user_identifier', ident);
            formData.append('reg_no', ident);
            formData.append('staff_id', ident);
            formData.append('email', ident);
            formData.append('user_role', role);
            formData.append('role', role);
            formData.append('issue_type', type);
            formData.append('description', desc);
            formData.append('message', desc);

            fetch('submit_issue.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = originalText;
                if (data.status === 'success') {
                    alert(data.message);
                    const modalEl = document.getElementById('adminIssueModal');
                    const modal = bootstrap.Modal.getInstance(modalEl);
                    if (modal) modal.hide();
                    document.getElementById('issueForm').reset();
                } else {
                    alert(data.message || 'Failed to submit issue request.');
                }
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = originalText;
                alert('Connection error while submitting request.');
            });
        }

        // Live SVG Clock Hands Sync
        function syncLoginClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('loginClockHour');
            const mEl = document.getElementById('loginClockMinute');
            const sEl = document.getElementById('loginClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }

        syncLoginClock();
        setInterval(syncLoginClock, 1000);
    </script>
</body>
</html>