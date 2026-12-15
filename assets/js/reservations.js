// Reservations page: the form adapts to the type (kg or sacks, ID required for priority), and the cancel dialog.
document.addEventListener("DOMContentLoaded", function () {
  var res = window.RES || { limitKg: 50, limitSacks: 5, sackKg: 50, units: {} };

  var form = document.getElementById("res-form");
  if (form) {
    var qty = document.getElementById("quantity");
    var qtyLabel = document.getElementById("qty-label");
    var qtyHint = document.getElementById("qty-hint");
    var idReq = document.getElementById("id-req");
    var name = document.getElementById("name");
    var submit = document.getElementById("res-submit");

    function category() {
      var checked = form.querySelector('input[name="category"]:checked');
      return checked ? checked.value : "regular";
    }

    function refresh() {
      var cat = category();
      if (cat === "sack") {
        qtyLabel.textContent = "Number of sacks";
        qty.setAttribute("inputmode", "numeric");
        var n = parseInt(qty.value, 10);
        qtyHint.textContent =
          "Up to " + res.limitSacks + " (" + res.sackKg + " kg each)" +
          (n > 0 ? ". " + n + " sack" + (n === 1 ? "" : "s") + " = " + (n * res.sackKg).toLocaleString() + " kg" : "");
      } else {
        qtyLabel.textContent = "Quantity (kg)";
        qty.setAttribute("inputmode", "decimal");
        qtyHint.textContent = "Up to " + res.limitKg + " kg per customer";
      }
      idReq.textContent = cat === "priority" ? "(required)" : "(optional)";
    }

    form.querySelectorAll('input[name="category"]').forEach(function (radio) {
      radio.addEventListener("change", function () {
        qty.value = "";
        refresh();
        qty.focus();
      });
    });
    qty.addEventListener("input", refresh);
    refresh();

    // One click, one reservation.
    form.addEventListener("submit", function () {
      submit.disabled = true;
      submit.textContent = "Saving...";
    });

    // Ready for the next person.
    var failed = form.querySelector(".alert-danger");
    (failed ? (document.getElementById("confirm-dup") || qty) : name).focus();
  }

  // ---- Cancel dialog ----
  var cancelModal = document.getElementById("cancelModal");
  if (cancelModal && window.bootstrap) {
    cancelModal.addEventListener("show.bs.modal", function (event) {
      var button = event.relatedTarget;
      if (!button) {
        return;
      }
      cancelModal.querySelector('[name="id"]').value = button.dataset.id || "";
      document.getElementById("cancel-queue").textContent = button.dataset.queue || "";
      document.getElementById("cancel-reason").value = "";
    });
    cancelModal.addEventListener("shown.bs.modal", function () {
      document.getElementById("cancel-reason").focus();
    });
  }
});