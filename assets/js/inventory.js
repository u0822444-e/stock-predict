// Inventory page: quick entry (type presets, name suggestions, no double saves) and the void dialog.
document.addEventListener("DOMContentLoaded", function () {
  var inv = window.INV || { parties: {}, types: {} };

  // ---- Entry form ----
  var form = document.getElementById("entry-form");
  if (form) {
    var commodity = document.getElementById("commodity");
    var partyLabel = document.getElementById("party-label");
    var partyList = document.getElementById("partyList");
    var quantity = document.getElementById("quantity");
    var saveButton = document.getElementById("save-entry");

    function selectedType() {
      var checked = form.querySelector('input[name="type"]:checked');
      return checked ? checked.value : null;
    }

    function applyType(changedByUser) {
      var type = selectedType();
      var meta = inv.types[type];
      if (!meta) {
        return;
      }
      partyLabel.textContent = meta.party;
      if (changedByUser) {
        // The usual commodity for this kind of entry (palay goes to the mill, rice comes back).
        for (var i = 0; i < commodity.options.length; i++) {
          if (commodity.options[i].value === meta.commodity) {
            commodity.value = meta.commodity;
            break;
          }
        }
      }
      partyList.innerHTML = "";
      (inv.parties[type] || []).forEach(function (name) {
        var option = document.createElement("option");
        option.value = name;
        partyList.appendChild(option);
      });
    }

    form.querySelectorAll('input[name="type"]').forEach(function (radio) {
      radio.addEventListener("change", function () {
        applyType(true);
        quantity.focus();
      });
    });
    applyType(false);

    // One click, one entry: stop a second tap while the first is saving.
    form.addEventListener("submit", function () {
      saveButton.disabled = true;
      saveButton.textContent = "Saving...";
    });

    // Ready for the next weighing.
    var hasErrors = !!form.querySelector(".alert-danger");
    if (hasErrors) {
      var confirmBox = document.getElementById("confirm-large");
      (confirmBox || quantity).focus();
    } else {
      quantity.focus();
    }
  }

  // ---- Void dialog ----
  var voidModal = document.getElementById("voidModal");
  if (voidModal && window.bootstrap) {
    voidModal.addEventListener("show.bs.modal", function (event) {
      var button = event.relatedTarget;
      if (!button) {
        return;
      }
      voidModal.querySelector('[name="id"]').value = button.dataset.id || "";
      document.getElementById("void-txn").textContent = button.dataset.txn || "";
      document.getElementById("void-detail").textContent = button.dataset.detail || "";
      document.getElementById("void-reason").value = "";
    });
    voidModal.addEventListener("shown.bs.modal", function () {
      document.getElementById("void-reason").focus();
    });
  }
});