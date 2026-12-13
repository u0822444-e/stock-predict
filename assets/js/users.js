// Behaviour for the Users page: confirmation dialog, edit-modal prefill,
// copying the one-time password, and reopening modals the server asked for.
document.addEventListener("DOMContentLoaded", function () {
  if (!window.bootstrap) {
    return;
  }

  // ---- Confirmation dialog (reset password, activate, deactivate) ----
  var confirmEl = document.getElementById("confirmModal");
  if (confirmEl) {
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
      form.submit(); // submit() does not fire the submit event, so no loop
    });

    confirmEl.addEventListener("shown.bs.modal", function () {
      cancelButton.focus(); // safe default for destructive actions
    });
    confirmEl.addEventListener("hidden.bs.modal", function () {
      pendingForm = null;
      okButton.disabled = false;
    });
  }

  // ---- Edit modal: fill from the button that opened it ----
  var editModal = document.getElementById("editUserModal");
  if (editModal) {
    editModal.addEventListener("show.bs.modal", function (event) {
      var button = event.relatedTarget;
      if (!button) {
        return;
      }
      editModal.querySelector('[name="id"]').value = button.dataset.id || "";
      editModal.querySelector("#e-username").textContent = button.dataset.username || "";
      editModal.querySelector("#e-name").value = button.dataset.fullName || "";
      editModal.querySelector("#e-role").value = button.dataset.role || "";
    });
  }

  // ---- Copy the one-time password ----
  var copyButton = document.getElementById("copyPassword");
  var passwordEl = document.getElementById("credentialPassword");
  if (copyButton && passwordEl) {
    copyButton.addEventListener("click", function () {
      var text = passwordEl.textContent.trim();

      function done(ok) {
        copyButton.textContent = ok ? "Copied" : "Press Ctrl+C";
        setTimeout(function () {
          copyButton.textContent = "Copy";
        }, 2000);
      }

      function fallback() {
        var range = document.createRange();
        range.selectNodeContents(passwordEl);
        var selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        var ok = false;
        try {
          ok = document.execCommand("copy");
        } catch (e) {
          ok = false;
        }
        done(ok);
      }

      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(function () {
          done(true);
        }, fallback);
      } else {
        fallback();
      }
    });
  }

  // ---- Modals the server wants open (validation errors, new credential) ----
  var auto = document.querySelector(".modal[data-auto-open]");
  if (auto) {
    new bootstrap.Modal(auto).show();
  }
});