// Forecasting page charts. Data comes from forecast.php as window.FORECAST (values in metric tons).
document.addEventListener("DOMContentLoaded", function () {
  var data = window.FORECAST;
  if (!data) {
    return;
  }

  function fail(canvas) {
    if (canvas) {
      canvas.parentNode.innerHTML =
        '<p class="text-muted mb-0">The chart could not be loaded. Check that assets/js/chart.umd.min.js exists.</p>';
    }
  }

  var demandCanvas = document.getElementById("demandChart");
  var stockCanvas = document.getElementById("stockChart");

  if (typeof Chart === "undefined") {
    fail(demandCanvas);
    fail(stockCanvas);
    return;
  }

  Chart.defaults.font.family =
    'system-ui, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif';
  Chart.defaults.font.size = 12;
  Chart.defaults.color = "#5f6877";

  var BLUE = "#3D5284";
  var BRICK = "#A84848";
  var GRID = "#e6e9ee";

  function tons(value) {
    return value === null || value === undefined
      ? ""
      : Number(value).toLocaleString(undefined, { maximumFractionDigits: 1 }) + " t";
  }

  // Dataset names starting with "_" are drawing helpers and stay out of the legend and tooltip.
  function baseOptions() {
    return {
      responsive: true,
      maintainAspectRatio: false,
      interaction: { mode: "index", intersect: false },
      plugins: {
        legend: {
          position: "top",
          align: "start",
          labels: {
            boxWidth: 12,
            boxHeight: 12,
            padding: 14,
            filter: function (item) {
              return item.text.charAt(0) !== "_";
            },
          },
        },
        tooltip: {
          padding: 8,
          cornerRadius: 2,
          filter: function (item) {
            return item.dataset.label.charAt(0) !== "_" && item.parsed.y !== null;
          },
          callbacks: {
            label: function (ctx) {
              return ctx.dataset.label + ": " + tons(ctx.parsed.y);
            },
          },
        },
      },
      scales: {
        y: {
          beginAtZero: true,
          grid: { color: GRID },
          border: { display: false },
          title: { display: true, text: "Metric tons" },
          ticks: {
            callback: function (v) {
              return Number(v).toLocaleString();
            },
          },
        },
        x: {
          grid: { display: false },
          ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 },
        },
      },
    };
  }

  // ---- Demand: actual, forecast and 80% range ----
  if (demandCanvas && data.demand) {
    var d = data.demand;
    new Chart(demandCanvas.getContext("2d"), {
      type: "line",
      data: {
        labels: d.labels,
        datasets: [
          {
            label: "Actual",
            data: d.actual,
            borderColor: BLUE,
            backgroundColor: BLUE,
            borderWidth: 2,
            pointRadius: 2,
            tension: 0.15,
          },
          {
            label: "_low",
            data: d.low,
            borderColor: "rgba(168, 72, 72, 0)",
            backgroundColor: "rgba(168, 72, 72, 0)",
            pointRadius: 0,
            tension: 0.15,
          },
          {
            label: "80% range",
            data: d.high,
            borderColor: "rgba(168, 72, 72, 0)",
            backgroundColor: "rgba(168, 72, 72, 0.15)",
            pointRadius: 0,
            tension: 0.15,
            fill: "-1", // fill down to the "_low" line
          },
          {
            label: "Forecast",
            data: d.forecast,
            borderColor: BRICK,
            backgroundColor: BRICK,
            borderWidth: 2,
            borderDash: [6, 4],
            pointRadius: 2,
            tension: 0.15,
          },
        ],
      },
      options: baseOptions(),
    });
  }

  // ---- Preparation: months of cover for each upcoming month, coloured by what the month needs ----
  var prepCanvas = document.getElementById("prepChart");
  if (prepCanvas && data.prep) {
    var p = data.prep;
    var LEVEL_COLORS = {
      stockout: "#b42323",
      low: "#d08a1f",
      watch: "#e3c77a",
      high: "#7f93bf",
      ok: "#c3cad8",
    };
    var prepOptions = baseOptions();
    prepOptions.scales.y.title.text = "Months of stock cover";
    prepOptions.scales.y.ticks.callback = function (v) {
      return Number(v).toLocaleString();
    };
    prepOptions.plugins.legend.display = false;
    prepOptions.plugins.tooltip.callbacks = {
      label: function (ctx) {
        if (ctx.dataset.type === "line") {
          return ctx.dataset.label;
        }
        return "Stock cover: " + Number(ctx.parsed.y).toLocaleString() + " months";
      },
      afterLabel: function (ctx) {
        var note = p.notes[ctx.dataIndex];
        return ctx.dataset.type === "line" || !note ? "" : note;
      },
    };
    new Chart(prepCanvas.getContext("2d"), {
      type: "bar",
      data: {
        labels: p.labels,
        datasets: [
          {
            type: "bar",
            label: "Months of cover",
            data: p.cover,
            backgroundColor: p.levels.map(function (l) {
              return LEVEL_COLORS[l] || LEVEL_COLORS.ok;
            }),
            borderWidth: 0,
            order: 2,
          },
          {
            type: "line",
            label: data.cover + "-month safety level",
            data: p.labels.map(function () {
              return data.cover;
            }),
            borderColor: "#8a5a00",
            backgroundColor: "#8a5a00",
            borderWidth: 1.5,
            borderDash: [5, 4],
            pointRadius: 0,
            tension: 0,
            order: 1,
          },
        ],
      },
      options: prepOptions,
    });
  }

  // ---- Stock: actual, projection, cautious case and safety level ----
  if (stockCanvas && data.stock) {
    var s = data.stock;
    new Chart(stockCanvas.getContext("2d"), {
      type: "line",
      data: {
        labels: s.labels,
        datasets: [
          {
            label: "Actual stock",
            data: s.actual,
            borderColor: BLUE,
            backgroundColor: BLUE,
            borderWidth: 2,
            pointRadius: 2,
            tension: 0.15,
          },
          {
            label: "Projected stock",
            data: s.central,
            borderColor: BRICK,
            backgroundColor: BRICK,
            borderWidth: 2,
            borderDash: [6, 4],
            pointRadius: 2,
            tension: 0.15,
          },
          {
            label: "Stress case: " + (data.noun || "demand") + " at the top of its range every month",
            data: s.cautious,
            borderColor: "#c58a8a",
            backgroundColor: "#c58a8a",
            borderWidth: 1.5,
            borderDash: [2, 3],
            pointRadius: 0,
            tension: 0.15,
          },
          {
            label: data.cover + "-month safety level",
            data: s.safety,
            borderColor: "#8a5a00",
            backgroundColor: "#8a5a00",
            borderWidth: 1.5,
            pointRadius: 0,
            tension: 0,
          },
        ],
      },
      options: baseOptions(),
    });
  }
});