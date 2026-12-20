// Window page: confirmation dialog, one-click release, coupon tidying, and a quiet auto-refresh.
document.addEventListener("DOMContentLoaded", function () {
  // ---- Confirmation dialog (skip, no-show) ----
  var confirmEl = document.getElementById("confirmModal");
  if (confirmEl && window.bootstrap) {
    var confirmModal = new bootstrap.Modal(confirmEl);
    var title = document.getElementById("confirmTitle");
    var message = document.getElementById("confirmMessage");
    var okButton = document.getElementById("confirmOk");
    var cancelButton = document.getElementById("confirmCancel");
    var pendingForm = null;

    document.querySelectorAll("form[data-confirm-message]").forEach(function (form) {
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        pendingForm = form;
        title.textContent = form.dataset.confirmTitle || "Confirm";
        message.textContent = form.dataset.confirmMessage;
        okButton.textContent = form.dataset.confirmButton || "Confirm";
        var danger = form.hasAttribute("data-confirm-danger");
        okButton.classList.toggle("btn-danger", danger);
        okButton.classList.toggle("btn-primary", !danger);
        confirmModal.show();
      });
    });
    okButton.addEventListener("click", function () {
      if (!pendingForm) {
        return;
      }
      var form = pendingForm;
      pendingForm = null;
      okButton.disabled = true;
      confirmModal.hide();
      form.submit();
    });
    confirmEl.addEventListener("shown.bs.modal", function () {
      cancelButton.focus();
    });
    confirmEl.addEventListener("hidden.bs.modal", function () {
      pendingForm = null;
      okButton.disabled = false;
    });
  }

  // ---- Release form: coupon tidy-up and no double release ----
  var coupon = document.getElementById("coupon");
  if (coupon) {
    coupon.addEventListener("input", function () {
      var start = coupon.selectionStart;
      var cleaned = coupon.value.toUpperCase().replace(/\s+/g, "");
      if (cleaned !== coupon.value) {
        coupon.value = cleaned;
        coupon.setSelectionRange(start, start);
      }
    });
    if (!coupon.disabled) {
      coupon.focus();
    }
  }
  [["release-form", "release-btn", "Releasing..."], ["call-next", null, null]].forEach(function (pair) {
    var el = document.getElementById(pair[0]);
    if (!el) {
      return;
    }
    var form = el.tagName === "FORM" ? el : el.closest("form");
    var button = pair[1] ? document.getElementById(pair[1]) : el;
    form.addEventListener("submit", function () {
      button.disabled = true;
      if (pair[2]) {
        button.textContent = pair[2];
      }
    });
  });

  // ---- Keep the waiting list fresh, but never while someone is typing ----
  setInterval(function () {
    var active = document.activeElement;
    var typing = active && /^(INPUT|SELECT|TEXTAREA)$/.test(active.tagName);
    var dirty = ["coupon", "call-q"].some(function (id) {
      var el = document.getElementById(id);
      return el && el.value.trim() !== "";
    });
    var modalOpen = document.querySelector(".modal.show");
    if (!typing && !dirty && !modalOpen && !document.hidden) {
      window.location.reload();
    }
  }, 20000);
});