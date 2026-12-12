// Password strength checker
const passwordInput = document.getElementById('password');
if (passwordInput) {
    const strengthBar = document.getElementById('strengthBar');
    const strengthText = document.getElementById('strengthText');
    
    passwordInput.addEventListener('input', function() {
        const password = this.value;
        let strength = 0;
        
        if (password.length >= 8) strength++;
        if (password.match(/[a-z]/) && password.match(/[A-Z]/)) strength++;
        if (password.match(/[0-9]/)) strength++;
        if (password.match(/[^a-zA-Z0-9]/)) strength++;
        
        strengthBar.className = 'password-strength-bar';
        
        if (strength === 0 || password.length === 0) {
            strengthBar.style.width = '0';
            strengthText.textContent = '';
        } else if (strength <= 2) {
            strengthBar.classList.add('strength-weak');
            strengthText.textContent = 'Weak password';
            strengthText.style.color = '#f44336';
        } else if (strength === 3) {
            strengthBar.classList.add('strength-medium');
            strengthText.textContent = 'Medium password';
            strengthText.style.color = '#ff9800';
        } else {
            strengthBar.classList.add('strength-strong');
            strengthText.textContent = 'Strong password';
            strengthText.style.color = '#4caf50';
        }
    });
}

// Form validation for registration
const registerForm = document.getElementById('registerForm');
if (registerForm) {
    registerForm.addEventListener('submit', function(e) {
        const password = document.getElementById('password').value;
        const confirmPassword = document.querySelector('input[name="confirm_password"]').value;
        
        if (password !== confirmPassword) {
            e.preventDefault();
            alert('Passwords do not match!');
            return false;
        }
        
        if (password.length < 8) {
            e.preventDefault();
            alert('Password must be at least 8 characters long!');
            return false;
        }
    });
}
// Show / hide password buttons
document.querySelectorAll('[data-toggle-pass]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var input = btn.parentElement.querySelector('input');
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.textContent = show ? 'Hide' : 'Show';
        btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
});

// Country code picker: show the chosen flag + code
document.querySelectorAll('[data-country-select]').forEach(function (select) {
    var pick = select.closest('.country-pick');
    function update() {
        var opt = select.options[select.selectedIndex];
        pick.querySelector('[data-country-flag]').textContent = opt.dataset.flag;
        pick.querySelector('[data-country-code]').textContent = opt.dataset.code;
    }
    select.addEventListener('change', update);
});

// Lockout countdown: ticks down the "Try again in m:ss" timer and keeps the
// submit button disabled until it reaches zero. The server enforces the lock
// on its own; this is only so the visitor can see how long to wait.
document.querySelectorAll('[data-countdown]').forEach(function (el) {
    var remaining = parseInt(el.dataset.countdown, 10) || 0;
    var buttons = document.querySelectorAll('[data-lock-button]');
    var endsAt = Date.now() + remaining * 1000;

    function setLocked(locked) {
        buttons.forEach(function (b) {
            b.disabled = locked;
            b.style.opacity = locked ? '0.55' : '';
            b.style.cursor = locked ? 'not-allowed' : '';
        });
    }

    function tick() {
        var left = Math.max(0, Math.round((endsAt - Date.now()) / 1000));
        if (left <= 0) {
            el.parentElement.textContent = 'You can try again now.';
            setLocked(false);
            return;
        }
        el.textContent = Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
        setTimeout(tick, 1000);
    }

    setLocked(true);
    tick();
});
