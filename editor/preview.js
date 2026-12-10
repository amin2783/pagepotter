// pagepotter: only pages in the editor's preview get this script (nginx adds it after <head> when
// the browser says the page is loading in a frame). It tells the editor about JavaScript errors and
// files that don't load, so they show under Errors next to PHP's. It does nothing else.
(function () {
  'use strict';
  var me = document.currentScript;
  var editor = me && me.getAttribute('data-editor');
  if (!editor || window.top === window || window.__pagepotterPreview) return;
  window.__pagepotterPreview = true;
  var seen = {}, count = 0;

  function send(data) {
    data.source = 'pagepotter-preview';
    data.page = location.href;
    // To the editor around the preview (a page in a frame of its own reaches it as the top).
    // Only a window of the editor's own address gets the message.
    try { window.parent.postMessage(data, editor); } catch (e) { /* not in the editor after all */ }
    if (window.top !== window.parent) try { window.top.postMessage(data, editor); } catch (e) { /* the same */ }
  }
  function report(data) {
    var key = [data.kind, data.message, data.file, data.line, data.url].join('|');
    if (seen[key] || count >= 30) return;   // a loop that keeps failing shows once
    seen[key] = true;
    count++;
    send(data);
  }

  // Capturing, so that files that don't load (<img>, <script>, <link> ...) come here too.
  window.addEventListener('error', function (e) {
    var t = e.target;
    if (t && t !== window && t.tagName) {
      report({ kind: 'load', tag: t.tagName.toLowerCase(), url: String(t.currentSrc || t.src || t.href || '') });
    } else {
      report({ kind: 'error', message: String(e.message || 'Error'), file: String(e.filename || ''), line: e.lineno || 0 });
    }
  }, true);
  window.addEventListener('unhandledrejection', function (e) {
    var r = e.reason;
    report({ kind: 'error', message: 'Uncaught (in promise) ' + String(r && r.message !== undefined ? r.name + ': ' + r.message : r),
             file: '', line: 0 });
  });
  send({ kind: 'start' });   // the page (re)loaded: its earlier errors are gone
})();
