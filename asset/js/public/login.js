/* Script for public/login.php */
const form = document.getElementById("loginForm");
const loadingOverlay = document.getElementById("loadingOverlay");
const loginError = document.getElementById("loginError");
const button = form.querySelector(".login-btn");

const ARROW_SVG = '<svg class="icon-svg btn-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><polyline points="14 5 21 12 14 19"/></svg>';

function setButtonIdle() {
    button.disabled = false;
    button.innerHTML = '<span class="btn-label">Sign In</span>' + ARROW_SVG;
}

// Password show/hide toggle
const toggleBtn = document.querySelector(".toggle-password");
const passwordInput = document.getElementById("passwordInput");

toggleBtn.addEventListener("click", function () {
    const showing = toggleBtn.classList.toggle("is-visible");
    passwordInput.type = showing ? "text" : "password";
    toggleBtn.setAttribute("aria-pressed", String(showing));
    toggleBtn.setAttribute("aria-label", showing ? "Hide password" : "Show password");
});

form.addEventListener("submit", function (e) {
    e.preventDefault();

    loginError.style.display = "none";
    loginError.textContent = "";

    button.disabled = true;
    button.innerHTML = '<span class="btn-label">Signing In...</span>';

    fetch("", {
        method: "POST",
        body: new FormData(form)
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            loadingOverlay.classList.add("show");

            // Short, honest loading animation — matches the globe
            // fill + plane arc (~1.1s), then redirect.
            setTimeout(() => {
                window.location.href = data.redirect;
            }, 1300);

        } else {
            setButtonIdle();
            loginError.textContent = data.error;
            loginError.style.display = "block";
        }
    })
    .catch(() => {
        setButtonIdle();
        loginError.textContent = "Unable to contact the server.";
        loginError.style.display = "block";
    });
});
