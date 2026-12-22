// Browser preview via speechSynthesis. Text never leaves the device for preview.
(function () {
  var text = document.getElementById('tts-text');
  if (!text) return;
  var count = document.getElementById('char-count');
  var voiceSel = document.getElementById('voice');
  var rate = document.getElementById('rate'), pitch = document.getElementById('pitch');
  var support = document.getElementById('voice-support');

  function updateCount() { if (count) count.textContent = text.value.length; }
  text.addEventListener('input', updateCount); updateCount();
  function bindRange(el, label) {
    if (!el) return;
    var out = document.getElementById(label);
    var show = function () { if (out) out.textContent = Number(el.value).toFixed(2) + (label === 'rate-val' ? '×' : ''); };
    el.addEventListener('input', show); show();
  }
  bindRange(rate, 'rate-val'); bindRange(pitch, 'pitch-val');

  var synth = window.speechSynthesis;
  function deviceVoices() { return synth ? synth.getVoices() : []; }
  function pickVoice(locale) {
    var vs = deviceVoices();
    return vs.find(function (v) { return v.lang && v.lang.toLowerCase() === locale.toLowerCase(); })
        || vs.find(function (v) { return v.lang && v.lang.toLowerCase().indexOf(locale.slice(0, 2).toLowerCase()) === 0; })
        || null;
  }
  function showSupport() {
    if (!support || !voiceSel) return;
    if (!synth) { support.textContent = 'Browser preview not supported here — try Chrome/Edge.'; return; }
    var opt = voiceSel.options[voiceSel.selectedIndex];
    var locale = opt ? opt.getAttribute('data-locale') : 'en-IN';
    var v = pickVoice(locale);
    support.textContent = v ? 'Device voice: ' + v.name + ' (' + v.lang + ')'
                            : 'No ' + locale + ' voice on this device — preview will use the default voice.';
  }
  if (voiceSel) voiceSel.addEventListener('change', showSupport);
  if (synth && synth.onvoiceschanged !== undefined) synth.onvoiceschanged = showSupport;
  showSupport();

  var preview = document.getElementById('preview-btn');
  var stop = document.getElementById('stop-btn');
  if (preview) preview.addEventListener('click', function () {
    if (!synth) { alert('Speech preview is not supported in this browser.'); return; }
    var value = text.value.trim();
    if (!value) { alert('Enter some text first.'); return; }
    synth.cancel();
    // Chunk long text: several engines cut off long utterances.
    var chunks = value.match(/[^.!?\n]+[.!?\n]*/g) || [value];
    var opt = voiceSel && voiceSel.options[voiceSel.selectedIndex];
    var locale = opt ? opt.getAttribute('data-locale') : 'en-IN';
    chunks.forEach(function (chunk) {
      var u = new SpeechSynthesisUtterance(chunk.trim());
      u.lang = locale;
      var v = pickVoice(locale); if (v) u.voice = v;
      u.rate = rate ? Number(rate.value) : 1;
      u.pitch = pitch ? Number(pitch.value) : 1;
      synth.speak(u);
    });
  });
  if (stop) stop.addEventListener('click', function () { if (synth) synth.cancel(); });
})();
