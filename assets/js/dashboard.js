// Dashboard activity chart. Data is supplied by dashboard.php as window.DASH.
document.addEventListener("DOMContentLoaded", function () {
  var canvas = document.getElementById("activityChart");
  var data = window.DASH;

  if (!canvas || !data) {
    return;
  }

  // If the library file is missing, say so instead of leaving an empty box.
  if (typeof Chart === "undefined") {
    canvas.parentNode.innerHTML =
      '<p class="text-muted mb-0">The chart could not be loaded. ' +
      "Check that assets/js/chart.umd.min.js exists.</p>";
    return;
  }

  Chart.defaults.font.family =
    'system-ui, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif';
  Chart.defaults.font.size = 12;
  Chart.defaults.color = "#5f6877";

  var BLUE = "#3D5284";
  var BRICK = "#A84848";

  function series(label, values, color) {
    return {
      label: label,
      data: values,
      borderColor: color,
      backgroundColor: color,
      borderWidth: 2,
      tension: 0.15,
      fill: false,
      pointRadius: 3,
      pointHoverRadius: 5,
    };
  }

  new Chart(canvas.getContext("2d"), {
    type: "line",
    data: {
      labels: data.labels,
      datasets: [
        series("Logins", data.logins, BLUE),
        series("Record changes", data.edits, BRICK),
      ],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      interaction: { mode: "index", intersect: false },
      plugins: {
        legend: {
          position: "top",
          align: "start",
          labels: { boxWidth: 12, boxHeight: 12, padding: 14 },
        },
        tooltip: { padding: 8, cornerRadius: 2 },
      },
      scales: {
        y: {
          beginAtZero: true,
          ticks: { precision: 0 },
          grid: { color: "#e6e9ee" },
          border: { display: false },
        },
        x: {
          grid: { display: false },
        },
      },
    },
  });
});