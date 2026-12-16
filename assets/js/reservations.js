// Reservations page: the form adapts to the type (kg or sacks, priority confirmation), and the cancel dialog.
document.addEventListener("DOMContentLoaded", function () {
  var res = window.RES || { limitKg: 50, limitSacks: 5, sackKg: 50 };

  var form = document.getElementById("res-form");
  if (form) {
    var coupon = document.getElementById("coupon");
    var qty = document.getElementById("quantity");
    var qtyLabel = document.getElementById("qty-label");
    var qtyHint = document.getElementById("qty-hint");
    var priorityBox = document.getElementById("priority-box");
    var eligibility = document.getElementById("eligibility");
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
        qtyHint.textContent = "Up to " + res.limitKg + " kg per coupon";
      }
      priorityBox.hidden = cat !== "priority";
      if (cat !== "priority") {
        eligibility.checked = false;
      }
    }

    form.querySelectorAll('input[name="category"]').forEach(function (radio) {
      radio.addEventListener("change", function () {
        qty.value = "";
        refresh();
        qty.focus();
      });
    });
    qty.addEventListener("input", refresh);

    // Coupon numbers are capital letters and digits; spaces are ignored, so tidy them as they are typed.
    coupon.addEventListener("input", function () {
      var start = coupon.selectionStart;
      var cleaned = coupon.value.toUpperCase().replace(/\s+/g, "");
      if (cleaned !== coupon.value) {
        coupon.value = cleaned;
        coupon.setSelectionRange(start, start);
      }
    });

    refresh();

    // One click, one reservation.
    form.addEventListener("submit", function () {
      submit.disabled = true;
      submit.textContent = "Saving...";
    });

    // Ready for the next coupon.
    var failed = form.querySelector(".alert-danger");
    (failed && coupon.value ? qty : coupon).focus();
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