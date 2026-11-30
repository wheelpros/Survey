/*
| The approval box on a post's details: the client's approval of a post
| before it goes out (api/content-approval-lib.php has the rules).
|
|   Staff (admin-content.html):
|     WzContentApproval.mountStaff(el, { token, id, published, canRequest, approval, onChange })
|   The client (content.html):
|     WzContentApproval.mountClient(el, { token, id, approval, onChange })
|
| approval is the post's approval from the API ({status, rounds}), or null
| when nobody asked. onChange(approval) runs after a successful request,
| take-back or answer, with the new approval. Text people typed is escaped,
| never treated as markup.
*/
(function () {
  "use strict";

  const LABELS = {
    pending: "Waiting for the client",
    approved: "Approved by the client",
    changes_requested: "Client asked for changes",
    edited: "Edited since the client approved it",
  };
  const CLIENT_LABELS = {
    pending: "Waiting for your approval",
    approved: "You approved this post",
    changes_requested: "You asked for changes",
    edited: "Updated since you approved it",
  };
  const MAX = 2000;

  function esc(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;").replace(/'/g, "&#39;");
  }

  function when(stamp) {
    if (!stamp) return "";
    const d = new Date(String(stamp).replace(" ", "T"));
    return isNaN(d) ? "" : d.toLocaleString(undefined, { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" });
  }

  /* Each round, newest first: who asked (and their note), then who answered. */
  function historyHtml(approval) {
    const rounds = (approval && approval.rounds) || [];
    if (!rounds.length) return "";
    return `<ol class="ca-history">${rounds.map((r) => `
      <li>
        <p><strong><bdi>${esc(r.requested_by)}</bdi></strong> asked for approval <time>${esc(when(r.requested_at))}</time></p>
        ${r.note ? `<blockquote dir="auto">${esc(r.note)}</blockquote>` : ""}
        ${r.answered_at ? `
          <p class="ca-answer ca-${esc(r.status)}"><strong><bdi>${esc(r.answered_by)}</bdi></strong>
            ${r.status === "approved" ? "approved it" : "asked for changes"} <time>${esc(when(r.answered_at))}</time></p>
          ${r.comment ? `<blockquote dir="auto">${esc(r.comment)}</blockquote>` : ""}` : ""}
      </li>`).join("")}</ol>`;
  }

  function statusHtml(approval, labels) {
    if (!approval) return "";
    return `<p class="ca-status ca-${esc(approval.status)}">${esc(labels[approval.status] || approval.status)}</p>`;
  }

  async function send(url, token, body, asForm) {
    const options = { method: "POST", headers: { Authorization: "Bearer " + token } };
    if (asForm) {
      options.body = new URLSearchParams(body);
    } else {
      options.headers["Content-Type"] = "application/json";
      options.body = JSON.stringify(body);
    }
    const res = await fetch(url, options);
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) throw new Error(data.message || "Something went wrong. Try again.");
    return data;
  }

  function showError(el, message) {
    const box = el.querySelector(".ca-error");
    box.textContent = message;
    box.hidden = !message;
  }

  /* ── Staff ── */

  function mountStaff(el, opts) {
    const approval = opts.approval;
    const pending = approval && approval.status === "pending";
    const canAsk = opts.canRequest && !opts.published && !pending;
    if (!approval && !canAsk) {
      el.hidden = true;
      el.innerHTML = "";
      return;
    }
    el.hidden = false;
    el.innerHTML = `
      <h5>Client approval</h5>
      ${statusHtml(approval, LABELS)}
      ${canAsk ? `
        <div class="ca-form">
          <label class="ca-label" for="caNote">Note for the client <span>(optional)</span></label>
          <textarea id="caNote" rows="2" maxlength="${MAX}" dir="auto" placeholder="What should they look at?"></textarea>
          <button type="button" class="ca-btn ca-primary" data-ca="request">${approval ? "Ask again" : "Request approval"}</button>
        </div>` : ""}
      ${pending && opts.canRequest ? `<button type="button" class="ca-btn" data-ca="withdraw">Take back the request</button>` : ""}
      <p class="ca-error" role="alert" hidden></p>
      ${historyHtml(approval)}`;

    el.querySelectorAll("[data-ca]").forEach((button) => {
      button.addEventListener("click", async () => {
        const action = button.dataset.ca;
        button.disabled = true;
        showError(el, "");
        try {
          const body = { action: action === "request" ? "request_approval" : "withdraw_approval", content_id: opts.id };
          if (action === "request") body.note = el.querySelector("#caNote").value.trim();
          const data = await send("api/admin-content.php", opts.token, body, true);
          if (opts.onChange) opts.onChange(data.approval);
          mountStaff(el, Object.assign({}, opts, { approval: data.approval }));
        } catch (err) {
          button.disabled = false;
          showError(el, err.message);
        }
      });
    });
  }

  /* ── The client ── */

  function mountClient(el, opts) {
    const approval = opts.approval;
    if (!approval) {
      el.hidden = true;
      el.innerHTML = "";
      return;
    }
    const pending = approval.status === "pending";
    el.hidden = false;
    el.innerHTML = `
      <h5>Your approval</h5>
      ${statusHtml(approval, CLIENT_LABELS)}
      ${pending ? `
        <div class="ca-form">
          <label class="ca-label" for="caComment">Comment <span>(needed if you ask for changes)</span></label>
          <textarea id="caComment" rows="3" maxlength="${MAX}" dir="auto" placeholder="What would you like changed?"></textarea>
          <div class="ca-actions">
            <button type="button" class="ca-btn ca-primary" data-ca="approve">Approve</button>
            <button type="button" class="ca-btn" data-ca="changes">Request changes</button>
          </div>
        </div>` : ""}
      <p class="ca-error" role="alert" hidden></p>
      ${historyHtml(approval)}`;

    el.querySelectorAll("[data-ca]").forEach((button) => {
      button.addEventListener("click", async () => {
        const decision = button.dataset.ca;
        const comment = el.querySelector("#caComment").value.trim();
        if (decision === "changes" && !comment) {
          showError(el, "Say what you'd like changed.");
          el.querySelector("#caComment").focus();
          return;
        }
        el.querySelectorAll("[data-ca]").forEach((b) => (b.disabled = true));
        showError(el, "");
        try {
          const data = await send("api/content-approval.php", opts.token, { id: opts.id, decision, comment }, false);
          if (opts.onChange) opts.onChange(data.approval);
          mountClient(el, Object.assign({}, opts, { approval: data.approval }));
        } catch (err) {
          el.querySelectorAll("[data-ca]").forEach((b) => (b.disabled = false));
          showError(el, err.message);
        }
      });
    });
  }

  window.WzContentApproval = { mountStaff, mountClient, LABELS, CLIENT_LABELS };
})();
