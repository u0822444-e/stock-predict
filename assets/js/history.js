// Historical Data page: add/edit modal, delete confirmation, reopening modals after server-side errors.
document.addEventListener("DOMContentLoaded", function () {
  if (!window.bootstrap) {
    return;
  }

  // ---- Add / edit one month ----
  var entryEl = document.getElementById("entryModal");
  if (entryEl) {
    var titleEl = document.getElementById("entryTitle");
    var fields = {
      month: document.getElementById("m-month"),
      commodity: document.getElementById("m-commodity"),
      incoming: document.getElementById("m-incoming"),
      outgoing: document.getElementById("m-outgoing"),
      millIn: document.getElementById("m-mill-in"),
      millOut: document.getElementById("m-mill-out"),
      ending: document.getElementById("m-ending"),
    };

    entryEl.addEventListener("show.bs.modal", function (event) {
      var button = event.relatedTarget;
      if (!button) {
        return; // opened by the server after an error: keep what was typed
      }
      var editing = button.dataset.mode === "edit";
      titleEl.textContent = editing ? "Edit month" : "Add month";

      // Month and commodity identify the record, so they are fixed when editing.
      fields.month.readOnly = editing;
      fields.commodity.readOnly = editing;

      fields.month.value = editing ? button.dataset.month : "";
      fields.commodity.value = editing ? button.dataset.commodity : fields.commodity.value || "Rice";
      fields.incoming.value = editing ? button.dataset.incoming : "";
      fields.outgoing.value = editing ? button.dataset.outgoing : "";
      fields.millIn.value = editing ? button.dataset.millIn : "";
      fields.millOut.value = editing ? button.dataset.millOut : "";
      fields.ending.value = editing ? button.dataset.ending : "";
    });
  }

  // ---- Confirmation dialog (delete) ----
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

  // ---- Modal the server wants open (validation errors) ----
  var auto = document.querySelector(".modal[data-auto-open]");
  if (auto) {
    new bootstrap.Modal(auto).show();
  }
});