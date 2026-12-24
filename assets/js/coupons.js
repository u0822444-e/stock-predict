// Coupons page: fill the void dialog, and stop a double click generating two batches.
document.addEventListener("DOMContentLoaded", function () {
  var form = document.getElementById("gen-form");
  if (form) {
    var button = document.getElementById("gen-btn");
    form.addEventListener("submit", function () {
      button.disabled = true;
      button.textContent = "Generating...";
    });
  }

  var voidModal = document.getElementById("voidModal");
  if (voidModal && window.bootstrap) {
    voidModal.addEventListener("show.bs.modal", function (event) {
      var button = event.relatedTarget;
      if (!button) {
        return;
      }
      voidModal.querySelector('[name="id"]').value = button.dataset.id || "";
      document.getElementById("void-no").textContent = button.dataset.no || "";
      document.getElementById("void-reason").value = "";
    });
    voidModal.addEventListener("shown.bs.modal", function () {
      document.getElementById("void-reason").focus();
    });
  }
});