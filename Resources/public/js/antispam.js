// Anti-spam, used with NyroDev\UtilityBundle\Services\AntiSpamService
// Import this file in your public JS: import "./../../vendor/nyrodev/utility-bundle/Resources/public/js/antispam.js";
(function () {
    if (window.nyrodevAntiSpamInitialized) {
        return;
    }
    window.nyrodevAntiSpamInitialized = true;

    // Only forms that received a real user interaction (trusted event) get the token.
    // "input" covers browser autofill, "click" covers assistive technologies (no pointerdown/keydown).
    // Events triggered by scripts (el.value = ..., el.click(), dispatchEvent) are not trusted.
    const humanForms = new WeakSet();
    ["keydown", "pointerdown", "touchstart", "click", "input"].forEach((eventName) => {
        document.addEventListener(
            eventName,
            (e) => {
                const form = e.isTrusted && e.target.closest ? e.target.closest("form") : null;
                if (form) {
                    humanForms.add(form);
                }
            },
            { capture: true, passive: true }
        );
    });

    // Copy the signed token into the form only on submit (capture phase, before other submit handlers)
    document.addEventListener(
        "submit",
        (e) => {
            if (!humanForms.has(e.target)) {
                return;
            }
            e.target.querySelectorAll("[data-antispam-token]").forEach((input) => {
                input.value = input.dataset.antispamToken;
            });
        },
        true
    );
})();
