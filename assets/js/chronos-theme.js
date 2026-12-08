/**
 * ChronosExam Theme Controller
 * Manages 3-way theme switching: Signature SaaS (Navy/Emerald), Light Mode, Dark Mode
 */

// Keep Bootstrap's own colour mode in sync with the selected theme so its
// built-in utilities (bg-body-secondary, bg-primary-subtle, text-body, table-light,
// close buttons, form controls...) follow it. Signature Emerald and Dark are dark; Light is light.
function applyBsMode(themeName) {
    document.documentElement.setAttribute('data-bs-theme', themeName === 'light' ? 'light' : 'dark');
}

function setTheme(themeName) {
    applyBsMode(themeName);
    if (themeName === 'signature') {
        document.documentElement.removeAttribute('data-theme');
        localStorage.setItem('chronos_theme', 'signature');
    } else {
        document.documentElement.setAttribute('data-theme', themeName);
        localStorage.setItem('chronos_theme', themeName);
    }
    updateThemeUI(themeName);
}

function updateThemeUI(themeName) {
    const activeTheme = themeName || localStorage.getItem('chronos_theme') || 'signature';
    const themeMeta = {
        signature: { icon: 'bi-shield-fill-check text-emerald', label: 'Signature Emerald Green' },
        light: { icon: 'bi-sun-fill text-warning', label: 'Light Mode' },
        dark: { icon: 'bi-moon-stars-fill text-info', label: 'Dark Mode' }
    };

    const current = themeMeta[activeTheme] || themeMeta['signature'];

    document.querySelectorAll('.theme-switcher-dropdown').forEach(dropdown => {
        const iconEl = dropdown.querySelector('.theme-icon-active');
        const labelEl = dropdown.querySelector('.theme-label-text');
        if (iconEl) {
            iconEl.className = 'bi ' + current.icon + ' theme-icon-active';
        }
        if (labelEl) {
            labelEl.textContent = current.label;
        }
        dropdown.querySelectorAll('.dropdown-item').forEach(item => {
            if (item.classList.contains('theme-opt-' + activeTheme)) {
                item.classList.add('active');
            } else {
                item.classList.remove('active');
            }
        });
    });
}

// Immediately apply saved theme and bind to DOMContentLoaded
(function () {
    const saved = localStorage.getItem('chronos_theme') || 'signature';
    applyBsMode(saved);
    if (saved && saved !== 'signature') {
        document.documentElement.setAttribute('data-theme', saved);
    } else {
        document.documentElement.removeAttribute('data-theme');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            updateThemeUI(saved);
        });
    } else {
        updateThemeUI(saved);
    }
})();
