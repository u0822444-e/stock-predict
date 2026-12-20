// Settings page: copy the display link, and confirm before replacing it.
document.addEventListener("DOMContentLoaded", function () {
  var copy = document.getElementById("copy-display");
  var url = document.getElementById("display-url");
  if (copy && url) {
    copy.addEventListener("click", function () {
      function done(ok) {
        copy.textContent = ok ? "Copied" : "Press Ctrl+C";
        setTimeout(function () {
          copy.textContent = "Copy";
        }, 2000);
      }
      function fallback() {
        url.select();
        var ok = false;
        try {
          ok = document.execCommand("copy");
        } catch (e) {}
        done(ok);
      }
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(url.value).then(function () {
          done(true);
        }, fallback);
      } else {
        fallback();
      }
    });
  }

  var confirmEl = document.getElementById("confirmModal");
  if (confirmEl && window.bootstrap) {
    var modal = new bootstrap.Modal(confirmEl);
    var pending = null;
    var ok = document.getElementById("confirmOk");
    document.querySelectorAll("form[data-confirm-message]").forEach(function (form) {
      form.addEventListener("submit", function (event) {
        event.preventDefault();
        pending = form;
        document.getElementById("confirmTitle").textContent = form.dataset.confirmTitle || "Confirm";
        document.getElementById("confirmMessage").textContent = form.dataset.confirmMessage;
        ok.textContent = form.dataset.confirmButton || "Confirm";
        ok.classList.toggle("btn-danger", form.hasAttribute("data-confirm-danger"));
        ok.classList.toggle("btn-primary", !form.hasAttribute("data-confirm-danger"));
        modal.show();
      });
    });
    ok.addEventListener("click", function () {
      if (pending) {
        var form = pending;
        pending = null;
        ok.disabled = true;
        modal.hide();
        form.submit();
      }
    });
    confirmEl.addEventListener("shown.bs.modal", function () {
      document.getElementById("confirmCancel").focus();
    });
    confirmEl.addEventListener("hidden.bs.modal", function () {
      pending = null;
      ok.disabled = false;
    });
  }
});