// One preference for header switches and appearance cards. Apply before paint.
(() => {
    const storageKey = location.pathname.includes('/admin/') ? 'reserva_admin_theme' : 'reserva_theme';
    const media = matchMedia('(prefers-color-scheme: dark)');
    const read = () => { try { return localStorage.getItem(storageKey); } catch { return null; } };
    const valid = value => ['light', 'dark', 'system'].includes(value);
    let preference = valid(read()) ? read() : 'light';
    const apply = () => {
        const effective = preference === 'system' ? (media.matches ? 'dark' : 'light') : preference;
        document.documentElement.dataset.theme = effective;
        document.querySelectorAll('#themeToggle').forEach(toggle => toggle.checked = effective === 'dark');
        document.querySelectorAll('[data-appearance-choice]').forEach(input => {
            input.checked = input.value === preference;
            input.closest('.ps-theme-card')?.classList.toggle('active', input.checked);
        });
        window.dispatchEvent(new CustomEvent('reserva:themechange', {detail: {preference, effective}}));
    };
    window.ReservaTheme = {
        getPreference: () => preference,
        set: value => {
            if (!valid(value)) return;
            preference = value;
            try { localStorage.setItem(storageKey, value); } catch { /* Still apply for this page. */ }
            apply();
        },
        sync: apply
    };
    media.addEventListener('change', () => { if (preference === 'system') apply(); });
    window.addEventListener('storage', event => {
        if (event.key !== storageKey) return;
        preference = valid(event.newValue) ? event.newValue : 'light'; apply();
    });
    document.addEventListener('DOMContentLoaded', apply);
    apply();
})();

document.addEventListener('DOMContentLoaded', () => {
    // Dropdown toggle logic
    const dropdownWrappers = document.querySelectorAll('.profile-dropdown-wrapper');
    dropdownWrappers.forEach(wrapper => {
        const btn = wrapper.querySelector('.profile-avatar-btn');
        if (btn) {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                const isExpanded = wrapper.getAttribute('aria-expanded') === 'true';
                
                // Close all others
                dropdownWrappers.forEach(w => w.setAttribute('aria-expanded', 'false'));
                
                // Toggle current
                wrapper.setAttribute('aria-expanded', !isExpanded);
            });
        }
    });

    // Close dropdown on click outside
    document.addEventListener('click', () => {
        dropdownWrappers.forEach(w => w.setAttribute('aria-expanded', 'false'));
    });

    // Prevent dropdown menu from closing when clicking inside it
    document.querySelectorAll('.profile-dropdown-menu').forEach(menu => {
        menu.addEventListener('click', (e) => {
            if (e.target.closest('.theme-row')) {
                e.stopPropagation();
            }
        });
    });

    // ── Ripple Theme Transition ──
    let rippleAnimating = false;

    function createRipple(originEl, newTheme) {
        if (rippleAnimating) return;
        rippleAnimating = true;

        // Get the current body background color to lock it during the transition
        const currentBg = window.getComputedStyle(document.body).backgroundColor;
        document.body.style.backgroundColor = currentBg;

        // Get the toggle position on screen
        const rect = originEl.getBoundingClientRect();
        const x = rect.left + rect.width / 2;
        const y = rect.top + rect.height / 2;

        // Calculate the max radius needed to cover the entire viewport
        const maxDist = Math.max(
            Math.hypot(x, y),
            Math.hypot(window.innerWidth - x, y),
            Math.hypot(x, window.innerHeight - y),
            Math.hypot(window.innerWidth - x, window.innerHeight - y)
        );

        // Create the ripple overlay
        const ripple = document.createElement('div');
        const diameter = maxDist * 2;
        ripple.className = 'theme-ripple';
        ripple.style.left = x + 'px';
        ripple.style.top = y + 'px';
        ripple.style.width = diameter + 'px';
        ripple.style.height = diameter + 'px';

        // Determine where to append and what color to use
        const adminLayout = document.querySelector('.admin-layout');
        const layout = adminLayout || document.body;

        // Set the ripple color to the DESTINATION theme's background
        if (newTheme === 'dark') {
            ripple.style.background = adminLayout ? '#1A0D30' : '#0D0518';
        } else {
            ripple.style.background = adminLayout ? '#F8FAFC' : '#FCFBFF';
        }

        layout.appendChild(ripple);

        // Add the transition class and apply the new theme IMMEDIATELY
        document.body.classList.add('theme-transitioning');
        window.ReservaTheme.set(newTheme);

        // Force reflow then start animation
        ripple.offsetWidth;
        ripple.classList.add('expanding');

        // When the ripple covers the screen
        ripple.addEventListener('animationend', () => {
            // Remove the body background lock so it matches the new theme
            document.body.style.backgroundColor = '';

            // Fade out the ripple
            ripple.classList.add('fading');
            ripple.addEventListener('animationend', () => {
                ripple.remove();
                
                // Remove the transition class
                setTimeout(() => {
                    document.body.classList.remove('theme-transitioning');
                    rippleAnimating = false;
                }, 100);
            }, { once: true });
        }, { once: true });
    }

    // Theme toggle – sync checkbox state on load
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    const themeCheckboxes = document.querySelectorAll('#themeToggle');
    themeCheckboxes.forEach(cb => {
        cb.checked = isDark;

        cb.addEventListener('change', () => {
            const newTheme = cb.checked ? 'dark' : 'light';

            // Sync all other toggles on the page (if any)
            themeCheckboxes.forEach(other => {
                if (other !== cb) other.checked = cb.checked;
            });

            // Find the toggle element to use as ripple origin
            const toggleCont = cb.closest('.theme-switch');
            if (toggleCont && !rippleAnimating) {
                createRipple(toggleCont, newTheme);
            } else {
                // Fallback: instant switch
                window.ReservaTheme.set(newTheme);
            }
        });
    });
});

// ── Profile Modal ──
function openProfileModal() {
    const modal = document.getElementById('profileModal');
    if (!modal) return;
    
    // Always ensure modal is a direct child of body before opening to avoid being trapped in hidden parents (like mobile nav)
    if (modal.parentElement !== document.body) {
        document.body.appendChild(modal);
    }

    // Close dropdown and mobile menu if open
    document.querySelectorAll('.profile-dropdown-wrapper').forEach(w => w.setAttribute('aria-expanded', 'false'));
    const navLinks = document.querySelector('.nav-links');
    if (navLinks && navLinks.classList.contains('active')) {
        navLinks.classList.remove('active');
        const menuToggle = document.querySelector('.menu-toggle');
        if (menuToggle) menuToggle.classList.remove('active');
    }

    // Reset alert
    const alert = document.getElementById('profileAlert');
    if (alert) { alert.style.display = 'none'; alert.className = 'profile-modal-alert'; }
    
    // Slight delay to ensure DOM move completes before adding active class (for transitions)
    setTimeout(() => {
        modal.classList.add('active');
    }, 10);
    
    document.body.style.overflow = 'hidden';
}

function closeProfileModal() {
    const modal = document.getElementById('profileModal');
    if (modal) {
        modal.classList.remove('active');
        document.body.style.overflow = '';
    }
}

// Close on overlay click
document.addEventListener('click', (e) => {
    if (e.target && e.target.id === 'profileModal') {
        closeProfileModal();
    }
});

// Close on Escape key
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeProfileModal();
});

// AJAX form submission
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('profileForm');
    if (!form || !form.hasAttribute('data-url')) return;

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('profileSaveBtn');
        const alert = document.getElementById('profileAlert');
        const url = form.getAttribute('data-url');

        btn.textContent = 'Saving...';
        btn.disabled = true;

        try {
            const formData = new FormData(form);
            const res = await fetch(url, { method: 'POST', body: formData });
            const data = await res.json();

            alert.style.display = 'block';
            alert.className = 'profile-modal-alert ' + (data.success ? 'alert-success' : 'alert-danger');
            alert.textContent = data.message;

            if (data.success) {
                // Update all name and avatar instances on the page
                document.querySelectorAll('.profile-name').forEach(el => el.textContent = data.name);
                document.querySelectorAll('.avatar-circle').forEach(el => el.textContent = data.initials);
                document.getElementById('modalAvatar').textContent = data.initials;
                document.getElementById('profileNameInput').value = data.name;

                // Clear password fields
                form.querySelector('[name="current_password"]').value = '';
                form.querySelector('[name="new_password"]').value = '';
            }
        } catch (err) {
            alert.style.display = 'block';
            alert.className = 'profile-modal-alert alert-danger';
            alert.textContent = 'An error occurred. Please try again.';
        }

        btn.textContent = 'Save Changes';
        btn.disabled = false;
    });
});
