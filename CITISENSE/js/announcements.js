/* ==========================================================================
   CitiSense Admin — Announcements
   --------------------------------------------------------------------------
   1. Picture picker (add / preview / remove before saving, drag and drop)
   2. Edit form (fills in text and existing pictures)
   3. Picture viewer (lightbox with previous / next)
   4. Comments under each announcement (post, reply, hide / show, delete)
   ========================================================================== */

(function () {
    "use strict";

    const CS = window.CitiSense;
    const MAX_BYTES = 5 * 1024 * 1024;
    const TYPES = ["image/jpeg", "image/png", "image/webp"];

    /* ------------------------------------------------------------------ */
    /* 1. Picture picker                                                   */
    /* ------------------------------------------------------------------ */

    function setupPicker(picker) {
        const input = picker.querySelector("[data-photo-input]");
        const list = picker.querySelector("[data-photo-list]");
        const errorBox = picker.querySelector("[data-photo-error]");
        const drop = picker.querySelector(".ann-picker-drop");
        const form = picker.closest("form");
        const max = Number(picker.dataset.max) || 6;

        let files = [];        // new File objects chosen in this session
        let existing = [];     // { id, url, removed } already saved

        function showError(message) {
            errorBox.textContent = message || "";
            errorBox.hidden = !message;
        }

        function keptCount() {
            return existing.filter((img) => !img.removed).length + files.length;
        }

        function syncInput() {
            const transfer = new DataTransfer();
            files.forEach((file) => transfer.items.add(file));
            input.files = transfer.files;
        }

        function tile(src, label, onRemove, removed) {
            const item = document.createElement("div");
            item.className = "ann-picker-item" + (removed ? " is-removed" : "");

            const img = document.createElement("img");
            img.src = src;
            img.alt = "";

            const button = document.createElement("button");
            button.type = "button";
            button.className = "ann-picker-remove";
            button.setAttribute("aria-label", removed ? "Keep " + label : "Remove " + label);
            button.innerHTML = removed
                ? '<i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i><span>Undo</span>'
                : '<i class="bi bi-x-lg" aria-hidden="true"></i><span>Remove</span>';
            button.addEventListener("click", onRemove);

            item.append(img, button);

            if (removed) {
                const note = document.createElement("span");
                note.className = "ann-picker-note";
                note.textContent = "Will be removed";
                item.append(note);
            }

            return item;
        }

        function render() {
            list.replaceChildren();

            existing.forEach((img, index) => {
                list.append(tile(img.url, "picture " + (index + 1), () => {
                    if (img.removed && keptCount() >= max) {
                        showError("You can keep at most " + max + " pictures.");
                        return;
                    }
                    img.removed = !img.removed;
                    showError("");
                    render();
                }, img.removed));
            });

            files.forEach((file, index) => {
                const url = URL.createObjectURL(file);
                const item = tile(url, file.name, () => {
                    files.splice(index, 1);
                    syncInput();
                    showError("");
                    render();
                }, false);
                item.querySelector("img").addEventListener("load", () => URL.revokeObjectURL(url), { once: true });
                item.classList.add("is-new");
                list.append(item);
            });

            // Hidden inputs tell the server which saved pictures to delete.
            form.querySelectorAll('input[name="removeImages[]"]').forEach((el) => el.remove());
            existing.filter((img) => img.removed).forEach((img) => {
                const hidden = document.createElement("input");
                hidden.type = "hidden";
                hidden.name = "removeImages[]";
                hidden.value = img.id;
                form.append(hidden);
            });

            list.hidden = list.children.length === 0;
            drop.hidden = keptCount() >= max;
        }

        function addFiles(newFiles) {
            const rejected = [];

            Array.from(newFiles).forEach((file) => {
                if (!TYPES.includes(file.type)) {
                    rejected.push("“" + file.name + "” is not a JPG, PNG or WEBP picture.");
                } else if (file.size > MAX_BYTES) {
                    rejected.push("“" + file.name + "” is larger than 5 MB.");
                } else if (keptCount() >= max) {
                    rejected.push("Only " + max + " pictures can be added.");
                } else {
                    files.push(file);
                }
            });

            syncInput();
            showError([...new Set(rejected)].join(" "));
            render();
        }

        input.addEventListener("change", () => {
            const chosen = Array.from(input.files);
            syncInput();       // restore the list kept so far…
            addFiles(chosen);  // …then add the new choice
        });

        ["dragenter", "dragover"].forEach((name) => drop.addEventListener(name, (event) => {
            event.preventDefault();
            drop.classList.add("is-dragging");
        }));
        ["dragleave", "drop"].forEach((name) => drop.addEventListener(name, () => drop.classList.remove("is-dragging")));
        drop.addEventListener("drop", (event) => {
            event.preventDefault();
            if (event.dataTransfer && event.dataTransfer.files.length) addFiles(event.dataTransfer.files);
        });

        picker.reset = function (existingImages) {
            files = [];
            existing = (existingImages || []).map((img) => ({ id: img.id, url: img.url, removed: false }));
            syncInput();
            showError("");
            render();
        };

        picker.reset([]);
    }

    document.querySelectorAll("[data-photo-picker]").forEach(setupPicker);

    // Show progress while pictures upload.
    document.querySelectorAll("[data-announcement-form]").forEach((form) => {
        form.addEventListener("submit", () => {
            const button = form.querySelector('button[type="submit"]');
            if (button) {
                button.disabled = true;
                button.textContent = form.querySelector("[data-photo-input]")?.files.length ? "Uploading…" : "Saving…";
            }
        });
    });

    // A fresh, empty picker each time "New Announcement" opens.
    document.addEventListener("click", (event) => {
        if (!(event.target instanceof Element)) return;
        if (event.target.closest('[data-modal-open="createModal"]')) {
            const picker = document.querySelector("#createModal [data-photo-picker]");
            if (picker && picker.reset) picker.reset([]);
        }
    }, true);

    /* ------------------------------------------------------------------ */
    /* 2. Edit form                                                        */
    /* ------------------------------------------------------------------ */

    document.addEventListener("click", (event) => {
        if (!(event.target instanceof Element)) return;
        const button = event.target.closest(".ann-edit-btn");
        if (!button) return;

        document.getElementById("editAnnouncementID").value = button.dataset.id;
        document.getElementById("editTitle").value = button.dataset.title;
        document.getElementById("editContent").value = button.dataset.content;

        const picker = document.querySelector("#editModal [data-photo-picker]");
        if (picker && picker.reset) {
            let images = [];
            try {
                images = JSON.parse(button.dataset.images || "[]");
            } catch (error) {
                images = [];
            }
            picker.reset(images);
        }

        CS.openModal("editModal");
    });

    /* ------------------------------------------------------------------ */
    /* 3. Picture viewer                                                   */
    /* ------------------------------------------------------------------ */

    const lightbox = document.getElementById("annLightbox");
    const lightboxImage = document.getElementById("annLightboxImage");
    const lightboxCount = document.getElementById("annLightboxCount");
    let gallery = [];
    let position = 0;

    function showPicture(index) {
        position = (index + gallery.length) % gallery.length;
        lightboxImage.src = gallery[position];
        lightboxCount.textContent = gallery.length > 1 ? "Picture " + (position + 1) + " of " + gallery.length : "";
        lightbox.querySelectorAll(".ann-lightbox-nav").forEach((nav) => { nav.hidden = gallery.length < 2; });
    }

    document.addEventListener("click", (event) => {
        if (!(event.target instanceof Element)) return;

        const photo = event.target.closest("[data-lightbox]");
        if (photo) {
            const group = photo.dataset.lightbox;
            gallery = [
                ...document.querySelectorAll('[data-lightbox="' + group + '"]'),
                ...document.querySelectorAll('[data-lightbox-extra="' + group + '"]')
            ].map((el) => el.dataset.src);
            const start = [...document.querySelectorAll('[data-lightbox="' + group + '"]')].indexOf(photo);
            showPicture(Math.max(0, start));
            CS.openModal(lightbox);
            return;
        }

        const step = event.target.closest("[data-lightbox-step]");
        if (step) showPicture(position + Number(step.dataset.lightboxStep));
    });

    document.addEventListener("keydown", (event) => {
        if (!lightbox.classList.contains("is-open") || gallery.length < 2) return;
        if (event.key === "ArrowRight") showPicture(position + 1);
        if (event.key === "ArrowLeft") showPicture(position - 1);
    });
})();

/* ------------------------------------------------------------------ */
/* 4. Comments under each announcement                                 */
/* ------------------------------------------------------------------ */

(function () {
    "use strict";

    const CS = window.CitiSense;

    async function postJSON(body) {
        const response = await fetch("announcement_comments_api.php", {
            method: "POST",
            headers: { "Content-Type": "application/json", Accept: "application/json" },
            body: JSON.stringify(body)
        });
        let data = null;
        try {
            data = await response.json();
        } catch (error) {
            throw new Error("The server sent an unexpected reply. Please try again.");
        }
        if (!response.ok || !data || !data.success) {
            throw new Error((data && data.message) || "Something went wrong. Please try again.");
        }
        return data;
    }

    function toggleFor(panel) {
        return document.querySelector('[data-comments-toggle="' + panel.dataset.announceId + '"]');
    }

    function fromHTML(html) {
        const template = document.createElement("template");
        template.innerHTML = html.trim();
        return template.content.firstElementChild;
    }

    /** Update the "N comments" text and the empty message after a change. */
    function refresh(panel, data) {
        const toggle = toggleFor(panel);
        if (toggle && typeof data.summary === "string") {
            toggle.querySelector("[data-comments-summary]").textContent = data.summary;
        }
        const empty = panel.querySelector("[data-comments-empty]");
        if (empty) empty.hidden = panel.querySelectorAll(".ann-comment").length > 0;
    }

    /* ---------------------------------------------------------------------
       New comments: "N new" badge on each announcement and the menu badge.
       The numbers always come from the server (annUnreadCommentCounts()).
       Comments count as viewed only when they are really shown: the comments
       are open, the browser tab is visible and the list is on screen. Then
       the page tells the server the newest comment it showed ("upTo"), so a
       comment that arrives a moment later stays new.
       --------------------------------------------------------------------- */

    /** Newest comment ID shown in a comment list (0 when empty). */
    function newestShown(panel) {
        let newest = 0;
        panel.querySelectorAll("[data-comment-id]").forEach((item) => {
            newest = Math.max(newest, Number(item.dataset.commentId) || 0);
        });
        return newest;
    }

    /** Show "N new" on an announcement's comments button (nothing at 0). */
    function setNewBadge(toggle, count) {
        if (!toggle) return;
        toggle.classList.toggle("has-unread", count > 0);
        let badge = toggle.querySelector("[data-comments-new]");
        if (count > 0) {
            if (!badge) {
                badge = document.createElement("span");
                badge.className = "cs-badge cs-badge-overdue no-dot";
                badge.setAttribute("data-comments-new", "");
                const chevron = toggle.querySelector(".ann-comments-chevron");
                toggle.insertBefore(badge, chevron);
            }
            badge.textContent = count + " new";
        } else if (badge) {
            badge.remove();
        }
    }

    /** The comments are really in front of the administrator. */
    function isShown(panel) {
        if (panel.hidden || document.hidden) return false;
        const box = panel.getBoundingClientRect();
        return box.bottom > 0 && box.top < window.innerHeight && box.height > 0;
    }

    /** After a "read" or "since" answer: page badge and menu badge from the server's numbers. */
    function applyNumbers(panel, data) {
        if (typeof data.unread === "number") setNewBadge(toggleFor(panel), data.unread);
        if (typeof data.totalUnread === "number" && CS.applyLiveCounts) {
            CS.applyLiveCounts({ comments: data.totalUnread });
        }
    }

    const reading = new WeakSet();
    async function markRead(panel) {
        const toggle = toggleFor(panel);
        if (!toggle || !toggle.classList.contains("has-unread") || !isShown(panel) || reading.has(panel)) return;
        const upTo = newestShown(panel);
        if (!upTo) return;
        reading.add(panel);
        try {
            const data = await postJSON({ action: "read", announceID: Number(panel.dataset.announceId), upTo });
            applyNumbers(panel, data);
        } catch (error) {
            /* Not important enough to bother the user: it is tried again on the next update. */
        } finally {
            reading.delete(panel);
        }
    }

    /** Add comments that are newer than the ones on the page (no reload, no duplicates). */
    const fetching = new WeakSet();
    async function addNewComments(panel) {
        if (fetching.has(panel)) return;
        fetching.add(panel);
        try {
            const data = await postJSON({ action: "since", announceID: Number(panel.dataset.announceId), after: newestShown(panel) });
            const list = panel.querySelector("[data-comment-list]");
            const atBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 40;
            (data.items || []).forEach((entry) => {
                if (panel.querySelector('[data-comment-id="' + entry.id + '"]')) return; // already shown
                const item = fromHTML(entry.html);
                if (!item) return;
                // Under the comment it answers (any level); top-level comments go in the main list.
                const replies = entry.parentID
                    ? panel.querySelector('[data-replies-for="' + entry.parentID + '"]')
                    : null;
                (replies || list).appendChild(item);
            });
            removeDeleted(panel, data);
            refresh(panel, data);
            applyNumbers(panel, data);
            if (atBottom) list.scrollTop = list.scrollHeight;
            markRead(panel);
        } catch (error) {
            /* tried again on the next update */
        } finally {
            fetching.delete(panel);
        }
    }

    /**
     * Comments deleted meanwhile (by a resident in the app, or in another
     * tab) leave the list; their replies stay and move to the place the
     * server gives ("Replying to a comment that was removed").
     */
    function removeDeleted(panel, data) {
        if (!Array.isArray(data.ids)) return;
        const exists = new Set(data.ids.map(Number));
        const toMove = (data.placed || []).filter((entry) => {
            const item = panel.querySelector('[data-comment-id="' + entry.id + '"]');
            if (!item || !item.parentElement) return false;
            const wanted = entry.parentID ? String(entry.parentID) : "";
            return (item.parentElement.dataset.repliesFor || "") !== wanted
                || !item.querySelector(":scope > .ann-comment-body .ann-reply-to.is-missing");
        });
        moveReplies(panel, toMove);
        panel.querySelectorAll("[data-comment-id]").forEach((item) => {
            if (!exists.has(Number(item.dataset.commentId))) item.remove();
        });
    }

    /* Every update from js/report-live.js (every 20 seconds on this page). */
    document.addEventListener("cs:live-data", (event) => {
        const info = (event.detail && event.detail.comments) || {};
        const unread = info.unread || {};
        const latest = info.latest || {};
        const counts = info.count || null;
        document.querySelectorAll(".ann-comments[data-announce-id]").forEach((panel) => {
            const id = panel.dataset.announceId;
            // A different number of comments than on the page: one was added or deleted.
            const countChanged = counts !== null
                && (Number(counts[id]) || 0) !== panel.querySelectorAll("[data-comment-id]").length;
            if ((!panel.hidden && (Number(latest[id]) || 0) > newestShown(panel)) || countChanged) {
                addNewComments(panel); // also updates the badges and marks shown comments as viewed
            } else {
                setNewBadge(toggleFor(panel), Number(unread[id]) || 0);
                markRead(panel);
            }
        });
    });

    /* Open comments that scroll into view, or a tab that comes back, count as viewed then. */
    if ("IntersectionObserver" in window) {
        const watcher = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) markRead(entry.target);
            });
        });
        document.querySelectorAll(".ann-comments[data-announce-id]").forEach((panel) => watcher.observe(panel));
    }
    document.addEventListener("visibilitychange", () => {
        if (document.hidden) return;
        document.querySelectorAll(".ann-comments[data-announce-id]").forEach((panel) => markRead(panel));
    });

    function setOpen(panel, open, focus) {
        const toggle = toggleFor(panel);
        panel.hidden = !open;
        if (toggle) toggle.setAttribute("aria-expanded", open ? "true" : "false");
        if (!open) return;
        markRead(panel);
        addNewComments(panel); // comments that arrived after the page loaded, shown (and counted as viewed) at once
        const list = panel.querySelector("[data-comment-list]");
        if (list && list.scrollHeight > list.clientHeight) list.scrollTop = list.scrollHeight;
        if (focus) panel.querySelector("textarea").focus({ preventScroll: true });
    }

    // Open / close
    document.addEventListener("click", (event) => {
        if (!(event.target instanceof Element)) return;
        const toggle = event.target.closest("[data-comments-toggle]");
        if (!toggle) return;
        const panel = document.getElementById("comments-" + toggle.dataset.commentsToggle);
        if (panel) setOpen(panel, panel.hidden, false);
    });

    // Post a comment
    document.querySelectorAll("[data-comment-form]").forEach((form) => {
        const panel = form.closest(".ann-comments");
        const textarea = form.querySelector("textarea");
        const button = form.querySelector('button[type="submit"]');

        // Ctrl/Cmd + Enter posts; plain Enter makes a new line.
        textarea.addEventListener("keydown", (event) => {
            if (event.key === "Enter" && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                form.requestSubmit();
            }
        });

        form.addEventListener("submit", async (event) => {
            event.preventDefault();
            const message = textarea.value.trim();
            if (!message) {
                CS.toast("Please write a comment first.", "error");
                textarea.focus();
                return;
            }

            const original = button.innerHTML;
            button.disabled = true;
            button.textContent = "Posting…";

            try {
                const data = await postJSON({ action: "add", announceID: Number(panel.dataset.announceId), message, seenUpTo: newestShown(panel) });
                const list = panel.querySelector("[data-comment-list]");
                const item = fromHTML(data.html);
                if (item) {
                    list.appendChild(item);
                    list.scrollTop = list.scrollHeight;
                }
                textarea.value = "";
                refresh(panel, data);
                CS.toast(data.message, "success");
                addNewComments(panel); // anything residents posted meanwhile
            } catch (error) {
                CS.toast(error.message, "error");
            } finally {
                button.disabled = false;
                button.innerHTML = original;
            }
        });
    });

    // Reply to a specific comment (like Facebook): a small form under that comment;
    // the reply is shown under it, at any level.
    function replyForm(commentItem) {
        let form = commentItem.querySelector(":scope > .ann-reply-form");
        if (form) return form;

        const id = "replyInput" + commentItem.dataset.commentId;
        form = document.createElement("form");
        form.className = "ann-reply-form";
        form.innerHTML =
            '<div class="ann-reply-label"><i class="bi bi-reply-fill" aria-hidden="true"></i> ' +
            '<span>Replying to <strong data-reply-name></strong></span>' +
            '<button type="button" class="ann-comment-action" data-reply-cancel>Cancel</button></div>' +
            '<label class="cs-sr-only" for="' + id + '">Write a reply</label>' +
            '<div class="ann-reply-row">' +
            '<textarea id="' + id + '" class="cs-textarea" rows="1" maxlength="2000" placeholder="Write a reply… (Ctrl + Enter to post)" required></textarea>' +
            '<button type="submit" class="cs-btn cs-btn-primary cs-btn-sm"><i class="bi bi-send" aria-hidden="true"></i> Reply</button>' +
            "</div>";
        // Right below the comment's text, above the replies it already has.
        const replies = commentItem.querySelector(":scope > .ann-replies");
        commentItem.insertBefore(form, replies);

        const textarea = form.querySelector("textarea");
        const button = form.querySelector('button[type="submit"]');
        const panel = commentItem.closest(".ann-comments");

        textarea.addEventListener("keydown", (event) => {
            if (event.key === "Enter" && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                form.requestSubmit();
            }
            if (event.key === "Escape") form.remove();
        });
        form.querySelector("[data-reply-cancel]").addEventListener("click", () => form.remove());

        form.addEventListener("submit", async (event) => {
            event.preventDefault();
            const message = textarea.value.trim();
            if (!message) {
                CS.toast("Please write a reply first.", "error");
                textarea.focus();
                return;
            }

            const original = button.innerHTML;
            button.disabled = true;
            button.textContent = "Posting…";
            try {
                const data = await postJSON({
                    action: "add",
                    announceID: Number(panel.dataset.announceId),
                    parentID: Number(commentItem.dataset.commentId),
                    message,
                    seenUpTo: newestShown(panel)
                });
                const list = commentItem.querySelector(":scope > .ann-replies");
                const item = fromHTML(data.html);
                if (item && list) {
                    list.appendChild(item);
                    item.scrollIntoView({ block: "nearest", behavior: "smooth" });
                }
                form.remove();
                refresh(panel, data);
                CS.toast(data.message, "success");
                addNewComments(panel); // anything residents posted meanwhile
            } catch (error) {
                CS.toast(error.message, "error");
                button.disabled = false;
                button.innerHTML = original;
            }
        });

        return form;
    }

    document.addEventListener("click", (event) => {
        if (!(event.target instanceof Element)) return;
        const reply = event.target.closest("[data-comment-reply]");
        if (!reply) return;

        const commentItem = reply.closest(".ann-comment");
        if (!commentItem) return;

        const form = replyForm(commentItem);
        form.querySelector("[data-reply-name]").textContent = reply.dataset.name;
        const textarea = form.querySelector("textarea");
        textarea.focus();
        form.scrollIntoView({ block: "nearest", behavior: "smooth" });
    });

    /**
     * After a comment was deleted: its replies stay. Move each one (with the
     * replies below it) to its new place from the server and show its new
     * heading ("Replying to a comment that was removed").
     */
    function moveReplies(panel, moved) {
        const list = panel.querySelector("[data-comment-list]");
        (moved || []).forEach((entry) => {
            const item = panel.querySelector('[data-comment-id="' + entry.id + '"]');
            const updated = fromHTML(entry.html || "");
            if (!item || !updated) return;

            const target = (entry.parentID && panel.querySelector('[data-replies-for="' + entry.parentID + '"]')) || list;
            // Keep the order of the conversation (older comments have lower IDs).
            const after = [...target.children].find((child) =>
                child.matches(".ann-comment") && Number(child.dataset.commentId) > entry.id);
            target.insertBefore(item, after || null);

            const oldBody = item.querySelector(":scope > .ann-comment-body");
            const newBody = updated.querySelector(":scope > .ann-comment-body");
            if (oldBody && newBody) oldBody.replaceWith(newBody);
            item.className = updated.className;
            ["data-parent-id", "data-root-id"].forEach((name) => {
                if (updated.hasAttribute(name)) item.setAttribute(name, updated.getAttribute(name));
                else item.removeAttribute(name);
            });
            updateTimes(item);
        });
    }

    // Hide / show a resident's comment, delete the barangay's own comment
    document.addEventListener("click", async (event) => {
        if (!(event.target instanceof Element)) return;
        const hide = event.target.closest("[data-comment-hide]");
        const remove = event.target.closest("[data-comment-delete]");
        if (!hide && !remove) return;

        const button = hide || remove;
        const item = button.closest(".ann-comment");
        const panel = button.closest(".ann-comments");

        let ok;
        let body;
        if (hide) {
            const hiding = hide.dataset.hidden === "1";
            ok = await CS.confirm({
                title: hiding ? "Hide this comment?" : "Show this comment again?",
                message: hiding
                    ? "Residents will no longer see this comment under the announcement. You can show it again later."
                    : "Residents will see this comment under the announcement again.",
                confirmText: hiding ? "Yes, Hide" : "Yes, Show",
                danger: hiding,
                icon: hiding ? "bi-eye-slash" : "bi-eye"
            });
            body = { action: "hide", commentID: Number(hide.dataset.commentHide), hidden: hiding };
        } else {
            // Only this comment is removed; replies to it stay.
            const hasReplies = !!item.querySelector(":scope > .ann-replies > .ann-comment");
            ok = await CS.confirm({
                title: "Delete your comment?",
                message: hasReplies
                    ? "This comment will be removed for everyone. The replies to it will stay. This cannot be undone."
                    : "This comment will be removed for everyone. This cannot be undone.",
                confirmText: "Yes, Delete",
                danger: true,
                icon: "bi-trash"
            });
            body = { action: "delete", commentID: Number(remove.dataset.commentDelete) };
        }
        if (!ok) return;

        button.disabled = true;
        try {
            const data = await postJSON(body);
            if (remove) {
                moveReplies(panel, data.moved);
                (data.removed || []).forEach((id) => {
                    const gone = panel.querySelector('[data-comment-id="' + id + '"]');
                    if (gone) gone.remove();
                });
                if (item.isConnected) item.remove();
            } else {
                const updated = fromHTML(data.html);
                if (updated) item.replaceWith(updated);
            }
            refresh(panel, data);
            CS.toast(data.message, "success");
        } catch (error) {
            button.disabled = false;
            CS.toast(error.message, "error");
        }
    });

    /* ---------------------------------------------------------------------
       "Just now", "2 minutes ago", … kept up to date while the page is open.
       Each <time> has data-time (when it was posted) and data-now (the
       server's clock when the HTML was made), so a wrong computer clock does
       not matter. Same wording as csTimeAgo() in partial/helpers.php; after
       30 days the date the server wrote stays.
       --------------------------------------------------------------------- */
    function timeAgo(seconds) {
        if (seconds < 60) return "Just now";
        if (seconds < 3600) {
            const m = Math.floor(seconds / 60);
            return m + (m === 1 ? " minute ago" : " minutes ago");
        }
        if (seconds < 86400) {
            const h = Math.floor(seconds / 3600);
            return h + (h === 1 ? " hour ago" : " hours ago");
        }
        const d = Math.floor(seconds / 86400);
        return d + (d === 1 ? " day ago" : " days ago");
    }

    function updateTimes(root) {
        (root || document).querySelectorAll(".ann-comment time[data-time]").forEach((time) => {
            if (!time.dataset.offset) {
                // Server clock minus this computer's clock, measured once.
                time.dataset.offset = String(Number(time.dataset.now) * 1000 - Date.now());
            }
            let seconds = Math.floor((Date.now() + Number(time.dataset.offset)) / 1000) - Number(time.dataset.time);
            if (seconds < 0 && seconds > -300) seconds = 0; // a few minutes ahead still counts as "just now"
            if (seconds < 0 || seconds >= 86400 * 30) return;
            const text = timeAgo(seconds);
            if (time.textContent !== text) time.textContent = text;
        });
    }
    updateTimes();
    setInterval(() => updateTimes(), 30000);
    document.addEventListener("visibilitychange", () => {
        if (!document.hidden) updateTimes();
    });

    // Links like announcements.php#comments-34 open those comments straight away.
    const match = /^#comments-(\d+)$/.exec(window.location.hash);
    if (match) {
        const panel = document.getElementById("comments-" + match[1]);
        if (panel) {
            setOpen(panel, true, false);
            panel.closest(".ann-card").scrollIntoView({ block: "start", behavior: "smooth" });
        }
    }
})();
