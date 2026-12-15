// Queue slip: Print button, and the print dialog opens by itself right after a reservation is saved.
document.addEventListener("DOMContentLoaded", function () {
  var button = document.getElementById("print-btn");
  if (button) {
    button.addEventListener("click", function () {
      window.print();
    });
  }
  if (document.body.dataset.autoprint === "1") {
    setTimeout(function () {
      window.print();
    }, 300);
  }
});