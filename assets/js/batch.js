// Batch reservation: switch between the two ways of choosing coupons, adapt the quantity to the type,
// and show how much rice the batch needs before it is sent.
document.addEventListener("DOMContentLoaded", function () {
  var cfg = window.BATCH || { limitKg: 50, limitSacks: 5, sackKg: 50, available: null };
  var form = document.getElementById("batch-form");
  if (!form) {
    return;
  }

  var paneList = document.getElementById("pane-list");
  var paneRange = document.getElementById("pane-range");
  var coupons = document.getElementById("coupons");
  var qty = document.getElementById("quantity");
  var qtyLabel = document.getElementById("qty-label");
  var qtyHint = document.getElementById("qty-hint");
  var priorityBox = document.getElementById("priority-box");
  var eligibility = document.getElementById("eligibility");
  var countNote = document.getElementById("count-note");
  var needNote = document.getElementById("need-note");
  var button = document.getElementById("batch-btn");

  function value(name) {
    var el = form.querySelector('input[name="' + name + '"]:checked');
    return el ? el.value : "";
  }

  function couponCount() {
    if (value("mode") === "range") {
      var from = parseInt(document.getElementById("from").value, 10);
      var to = parseInt(document.getElementById("to").value, 10);
      return from > 0 && to >= from ? to - from + 1 : 0;
    }
    return coupons.value.split(/[\s,;]+/).filter(Boolean).length;
  }

  function perCouponKg() {
    var n = parseFloat(String(qty.value).replace(/,/g, ""));
    if (!(n > 0)) {
      return 0;
    }
    return value("category") === "sack" ? n * cfg.sackKg : n;
  }

  function refresh() {
    var range = value("mode") === "range";
    paneList.hidden = range;
    paneRange.hidden = !range;

    var cat = value("category");
    priorityBox.hidden = cat !== "priority";
    if (cat !== "priority") {
      eligibility.checked = false;
    }
    if (cat === "sack") {
      qtyLabel.textContent = "Sacks each";
      qty.setAttribute("inputmode", "numeric");
      qtyHint.textContent = "Up to " + cfg.limitSacks + " per coupon (" + cfg.sackKg + " kg each)";
    } else {
      qtyLabel.textContent = "Quantity each (kg)";
      qty.setAttribute("inputmode", "decimal");
      qtyHint.textContent = "Up to " + cfg.limitKg + " kg per coupon";
    }

    var n = couponCount();
    countNote.textContent = n + " coupon" + (n === 1 ? "" : "s");

    var each = perCouponKg();
    if (n > 0 && each > 0) {
      var total = n * each;
      var text = n + " coupon" + (n === 1 ? "" : "s") + " &times; " + each.toLocaleString() + " kg = <strong>" + total.toLocaleString() + " kg</strong> of rice";
      if (cfg.available !== null) {
        text += " (still available: " + Math.max(0, cfg.available).toLocaleString() + " kg)";
        needNote.className = "alert py-2 " + (total > cfg.available ? "alert-warning" : "alert-secondary");
        if (total > cfg.available) {
          text += ". There is not enough for all of them: the later coupons will be refused.";
        }
      } else {
        needNote.className = "alert alert-secondary py-2";
      }
      needNote.innerHTML = text;
      needNote.hidden = false;
    } else {
      needNote.hidden = true;
    }
  }

  form.addEventListener("input", refresh);
  form.addEventListener("change", refresh);

  // Scanners usually end each code with Enter: in the list that just starts a new line, which is what we want.
  // Tidy the pasted text so each coupon sits on its own line, in capitals.
  coupons.addEventListener("blur", function () {
    coupons.value = coupons.value.toUpperCase().split(/[\s,;]+/).filter(Boolean).join("\n");
    refresh();
  });

  form.addEventListener("submit", function () {
    button.disabled = true;
    button.textContent = "Reserving...";
  });

  refresh();
  (value("mode") === "range" ? document.getElementById("batch_id") : coupons).focus();
});