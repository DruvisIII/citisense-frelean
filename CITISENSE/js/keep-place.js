/*
 * Tabs, filters, page numbers and searches reload the page. Inside an
 * element marked data-keep-place, they keep that element where it was on
 * the screen instead of jumping back to the top of the page.
 *
 * The element's distance from the top of the window is remembered (not
 * the page scroll), so it also lands right when pictures above it finish
 * loading later. Only links and forms that come back to this same page
 * are remembered.
 */
(function () {
    "use strict";
    const box = document.querySelector("[data-keep-place]");
    if (!box) return;
    const KEY = "csKeepPlace:" + location.pathname;

    function samePage(url) {
        try {
            const target = new URL(url, location.href);
            return target.origin === location.origin
                && target.pathname === location.pathname
                && !target.searchParams.has("download");
        } catch (error) {
            return false;
        }
    }

    function remember() {
        try {
            sessionStorage.setItem(KEY, String(box.getBoundingClientRect().top));
        } catch (error) { /* private mode: just scroll to the top as before */ }
    }

    box.addEventListener("click", (event) => {
        const link = event.target.closest("a[href]");
        if (!link || !box.contains(link) || link.target === "_blank") return;
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) return;
        if (samePage(link.href)) remember();
    });
    box.addEventListener("submit", (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        // getAttribute: a field named "action" hides form.action.
        const action = form.getAttribute("action");
        if (samePage(action ? action : location.href)) remember();
    });

    let saved = null;
    try {
        saved = sessionStorage.getItem(KEY);
        sessionStorage.removeItem(KEY);
    } catch (error) {
        saved = null;
    }
    if (saved === null || !isFinite(Number(saved))) return;
    // Something went wrong: stay at the top, where the error is shown.
    const shownError = [...document.querySelectorAll(".cs-alert-error")]
        .some((alert) => !alert.hidden && !alert.closest(".cs-modal"));
    if (shownError) return;

    if ("scrollRestoration" in history) history.scrollRestoration = "manual";
    function restore() {
        window.scrollTo(0, window.scrollY + box.getBoundingClientRect().top - Number(saved));
    }
    restore();
    window.addEventListener("load", restore, { once: true });
})();
