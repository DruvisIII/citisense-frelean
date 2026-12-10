/* ==========================================================================
   CitiSense Admin — show / hide password (eye button inside the field)
   --------------------------------------------------------------------------
   One handler for every password field (Log in, Forgot password, Settings):
     <button type="button" data-toggle-password="inputId" aria-pressed="false">
         <i class="bi bi-eye" aria-hidden="true"></i><span>Show</span>
     </button>
   A click switches the field between hidden and visible text, and the icon,
   the label ("Show" / "Hide") and aria-pressed always match what is shown.
   ========================================================================== */

(function () {
    "use strict";

    document.addEventListener("click", function (event) {
        const button = event.target.closest("[data-toggle-password]");
        if (!button) return;
        const input = document.getElementById(button.dataset.togglePassword);
        if (!input) return;

        const show = input.type === "password";
        input.type = show ? "text" : "password";
        button.setAttribute("aria-pressed", show ? "true" : "false");
        button.setAttribute("aria-label", show ? "Hide password" : "Show password");
        const icon = button.querySelector("i");
        const label = button.querySelector("span");
        if (icon) icon.className = "bi " + (show ? "bi-eye-slash" : "bi-eye");
        if (label) label.textContent = show ? "Hide" : "Show";
        input.focus();
    });
})();
