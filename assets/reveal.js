/*
| WzReveal(el): scroll el to the top of the window, smoothly where motion is
| welcome. Some browsers drop a smooth scroll (a busy page, an embedded view,
| a layout change while it runs), so if el still isn't there shortly after,
| it jumps the rest of the way. Used by the Content pages to bring a post's
| details into view.
*/
(function () {
  "use strict";
  window.WzReveal = function (el) {
    if (!el) return;
    const reduce = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    el.scrollIntoView({ block: "start", behavior: reduce ? "auto" : "smooth" });
    if (reduce) return;
    setTimeout(function () {
      if (Math.abs(el.getBoundingClientRect().top) > 40) el.scrollIntoView({ block: "start" });
    }, 700);
  };
})();
