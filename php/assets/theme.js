// Licht/donker: de keuze staat in localStorage ("light" of "dark"); zonder
// keuze volgt de app het systeem. Dit script staat in <head>, zodat het thema
// gezet is voor de pagina tekent (geen witte flits in donkere modus).
(function () {
  var KEY = "theme";
  var root = document.documentElement;
  var stored = null;
  try { stored = localStorage.getItem(KEY); } catch (e) {}
  if (stored === "light" || stored === "dark") root.setAttribute("data-theme", stored);

  var current = function () {
    var t = root.getAttribute("data-theme");
    if (t) return t;
    return window.matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light";
  };
  var paint = function (btn) {
    var dark = current() === "dark";
    btn.textContent = dark ? "☀︎" : "☾";
    btn.title = dark ? "Licht thema" : "Donker thema";
  };

  document.addEventListener("DOMContentLoaded", function () {
    document.querySelectorAll(".theme-toggle").forEach(function (btn) {
      paint(btn);
      btn.addEventListener("click", function () {
        var next = current() === "dark" ? "light" : "dark";
        root.setAttribute("data-theme", next);
        try { localStorage.setItem(KEY, next); } catch (e) {}
        paint(btn);
      });
    });
  });
})();
