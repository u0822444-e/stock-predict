// System Health: stop double-clicks while a backup is running (it can take a few seconds).
document.addEventListener("DOMContentLoaded", function () {
  var form = document.getElementById("backup-form");
  if (!form) {
    return;
  }
  form.addEventListener("submit", function () {
    var button = form.querySelector('button[type="submit"]');
    if (button) {
      button.disabled = true;
      button.textContent = "Backing up...";
    }
  });
});