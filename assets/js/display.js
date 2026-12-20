// Waiting-area display: shows what each window is serving and announces new calls.
// The decision logic (who was just called, what to say) is in plain functions so it can be tested
// without a browser; everything that touches the page or the speakers is below them.
(function (root) {
  "use strict";

  /** window number -> event id, so the next poll can tell what changed. */
  function eventMap(windows) {
    var map = {};
    (windows || []).forEach(function (w) {
      map[String(w.no)] = w.event || null;
    });
    return map;
  }

  /**
   * Which windows have a new call since the last poll?
   * `prev` is null on the very first poll: the screen just shows what is there, it does not announce.
   */
  function detectCalls(prev, windows) {
    var calls = [];
    if (prev === null) {
      return calls;
    }
    (windows || []).forEach(function (w) {
      if (w.event && prev[String(w.no)] !== w.event) {
        calls.push({ no: w.no, queue: w.queue, line: w.line });
      }
    });
    return calls;
  }

  /** "R-003" -> "R 0 0 3", so the voice reads it digit by digit. */
  function spellQueue(queue) {
    return String(queue).replace(/[^A-Za-z0-9]/g, "").split("").join(" ");
  }

  /** What to say for one call, as a list of utterances. Each is said once. */
  function phrases(call, lang) {
    var q = spellQueue(call.queue);
    var en = { text: "Now serving " + q + ", at Window " + call.no + ".", lang: "en-US" };
    var fil = { text: "Numero " + q + ", pakipunta po sa Window " + call.no + ".", lang: "fil-PH" };
    if (lang === "fil") {
      return [fil, fil];
    }
    if (lang === "both") {
      return [en, fil];
    }
    return [en, en];
  }

  var api = { eventMap: eventMap, detectCalls: detectCalls, spellQueue: spellQueue, phrases: phrases };
  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
    return;
  }

  /* ------------------------------------------------------------------ browser only */

  var body = document.body;
  var FEED = body.dataset.feed;
  var LANG = body.dataset.lang || "en";
  var TZ = body.dataset.tz || undefined;
  var POLL_MS = 2500;
  var FLASH_MS = 14000;

  var els = {
    windows: document.getElementById("windows"),
    next: document.getElementById("next"),
    waiting: document.getElementById("waiting"),
    state: document.getElementById("state"),
    conn: document.getElementById("conn"),
    clock: document.getElementById("clock"),
    date: document.getElementById("date"),
    overlay: document.getElementById("start-overlay"),
    start: document.getElementById("start-btn"),
    mute: document.getElementById("mute-btn"),
  };

  var prevEvents = null; // null until the first snapshot arrives
  var flashUntil = {}; // window no -> time the highlight ends
  var clockOffset = 0; // server time minus this screen's clock
  var failures = 0;
  var soundOn = false;
  var muted = false;

  function esc(text) {
    var d = document.createElement("div");
    d.textContent = text == null ? "" : String(text);
    return d.innerHTML;
  }

  function render(snap) {
    var n = snap.windows.length;
    els.windows.style.setProperty("--cols", n <= 2 ? n : n <= 4 ? 2 : n <= 6 ? 3 : 4);
    els.windows.innerHTML = snap.windows
      .map(function (w) {
        var flashing = flashUntil[w.no] && flashUntil[w.no] > Date.now();
        var line = w.line ? String(w.line).toLowerCase() : "";
        return (
          '<div class="win' + (w.queue ? "" : " idle") + (flashing ? " flash" : "") + (line ? " line-" + esc(line) : "") + '" data-no="' + w.no + '">' +
          '<div class="win-label">Window ' + w.no + "</div>" +
          '<div class="win-number">' + (w.queue ? esc(w.queue) : "&ndash;") + "</div>" +
          '<div class="win-line">' + (w.queue ? esc(w.line) + " line" : "Ready") + "</div></div>"
        );
      })
      .join("");

    els.next.innerHTML = snap.next.length
      ? snap.next
          .map(function (r) {
            return '<li class="line-' + esc(String(r.line).toLowerCase()) + '"><strong>' + esc(r.queue) + "</strong><span>" + esc(r.line) + "</span></li>";
          })
          .join("")
      : '<li class="empty">No one is waiting</li>';

    var w = snap.waiting;
    els.waiting.textContent =
      "Waiting: " + w.total + (w.total ? " (Priority " + w.priority + ", Regular " + w.regular + ", Sack " + w.sack + ")" : "");
    els.state.textContent = (snap.open ? "Windows are open" : "Windows are closed") + ", " + snap.hours;
    els.date.textContent = snap.date;
  }

  /* ---------- sound ---------- */

  var audio = null;

  function chime() {
    return new Promise(function (resolve) {
      try {
        audio = audio || new (window.AudioContext || window.webkitAudioContext)();
        var t = audio.currentTime;
        [[880, 0], [659, 0.32]].forEach(function (tone) {
          var osc = audio.createOscillator();
          var gain = audio.createGain();
          osc.type = "sine";
          osc.frequency.value = tone[0];
          gain.gain.setValueAtTime(0.0001, t + tone[1]);
          gain.gain.exponentialRampToValueAtTime(0.5, t + tone[1] + 0.03);
          gain.gain.exponentialRampToValueAtTime(0.0001, t + tone[1] + 0.6);
          osc.connect(gain);
          gain.connect(audio.destination);
          osc.start(t + tone[1]);
          osc.stop(t + tone[1] + 0.65);
        });
        setTimeout(resolve, 1000);
      } catch (e) {
        resolve();
      }
    });
  }

  /**
   * A voice for the language, or null to let the browser choose. Filipino (fil-PH) is matched on
   * "fil" or "tl" only: matching on the first two letters would pick a Finnish voice.
   */
  function pickVoice(lang) {
    var voices = (window.speechSynthesis && window.speechSynthesis.getVoices()) || [];
    var want = lang.toLowerCase();
    var prefixes = want.indexOf("fil") === 0 ? ["fil", "tl"] : [want, want.slice(0, 2)];
    for (var i = 0; i < prefixes.length; i++) {
      for (var j = 0; j < voices.length; j++) {
        var vl = (voices[j].lang || "").toLowerCase().replace("_", "-");
        if (vl.indexOf(prefixes[i]) === 0) {
          return voices[j];
        }
      }
    }
    return null;
  }

  function speak(item) {
    return new Promise(function (resolve) {
      if (!("speechSynthesis" in window)) {
        resolve();
        return;
      }
      var u = new SpeechSynthesisUtterance(item.text);
      u.lang = item.lang;
      u.rate = 0.9;
      var voice = pickVoice(item.lang);
      if (voice) {
        u.voice = voice;
      }
      var done = false;
      function finish() {
        if (!done) {
          done = true;
          resolve();
        }
      }
      u.onend = finish;
      u.onerror = finish;
      setTimeout(finish, 9000); // some browsers never fire onend
      window.speechSynthesis.speak(u);
    });
  }

  var queue = [];
  var busy = false;

  function pump() {
    if (busy || !queue.length) {
      return;
    }
    busy = true;
    var call = queue.shift();
    var say = muted || !soundOn ? Promise.resolve() : chime().then(function () {
      return phrases(call, LANG).reduce(function (p, item) {
        return p.then(function () {
          return muted ? null : speak(item);
        });
      }, Promise.resolve());
    });
    say.then(function () {
      busy = false;
      setTimeout(pump, 400);
    });
  }

  /* ---------- polling ---------- */

  function apply(snap) {
    clockOffset = snap.epoch * 1000 - Date.now();
    detectCalls(prevEvents, snap.windows).forEach(function (call) {
      flashUntil[call.no] = Date.now() + FLASH_MS;
      queue.push(call);
    });
    prevEvents = eventMap(snap.windows);
    render(snap);
    pump();
  }

  function poll() {
    fetch(FEED, { cache: "no-store" })
      .then(function (r) {
        if (!r.ok) {
          throw new Error("HTTP " + r.status);
        }
        return r.json();
      })
      .then(function (snap) {
        failures = 0;
        els.conn.hidden = true;
        apply(snap);
      })
      .catch(function () {
        failures++;
        if (failures >= 2) {
          els.conn.hidden = false;
        }
      })
      .then(function () {
        setTimeout(poll, POLL_MS);
      });
  }

  function tickClock() {
    var now = new Date(Date.now() + clockOffset);
    try {
      els.clock.textContent = now.toLocaleTimeString("en-PH", { hour: "numeric", minute: "2-digit", second: "2-digit", timeZone: TZ });
    } catch (e) {
      els.clock.textContent = now.toLocaleTimeString();
    }
    // the highlight fades on its own even if nothing else changes
    document.querySelectorAll(".win.flash").forEach(function (el) {
      if (!(flashUntil[el.dataset.no] > Date.now())) {
        el.classList.remove("flash");
      }
    });
  }

  els.start.addEventListener("click", function () {
    soundOn = true;
    els.overlay.hidden = true;
    body.classList.add("running");
    try {
      audio = audio || new (window.AudioContext || window.webkitAudioContext)();
      audio.resume();
    } catch (e) {}
    try {
      var el = document.documentElement;
      (el.requestFullscreen || el.webkitRequestFullscreen || function () {}).call(el);
    } catch (e) {}
    // a short spoken test also unlocks speech in browsers that need a first user-triggered utterance
    if ("speechSynthesis" in window) {
      var hello = new SpeechSynthesisUtterance("Display ready.");
      hello.volume = 0.4;
      window.speechSynthesis.speak(hello);
    }
  });

  els.mute.addEventListener("click", function () {
    muted = !muted;
    els.mute.textContent = muted ? "Sound off" : "Sound on";
    els.mute.setAttribute("aria-pressed", muted ? "true" : "false");
    if (muted && "speechSynthesis" in window) {
      window.speechSynthesis.cancel();
    }
  });

  var initial = null;
  try {
    initial = JSON.parse(document.getElementById("initial").textContent);
  } catch (e) {}
  if (initial) {
    apply(initial);
  }
  setInterval(tickClock, 1000);
  tickClock();
  setTimeout(poll, POLL_MS);
})(typeof window !== "undefined" ? window : this);