// Satış sitesi üst çubuğu: tema açılır listesi yerine tek simge düğmesi (açık ⇄ koyu), her tıklamada değişir.
// Seçim saas.js'in mevcut tema listesi üzerinden uygulanır (aynı kayıt anahtarı, kilitli temaya saygı).
const select = document.querySelector(".head-actions select.theme");
if (select) {
  const html = document.documentElement;
  const sun = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><circle cx="12" cy="12" r="4.2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
  const moon = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M20.5 14.6A8.5 8.5 0 0 1 9.4 3.5a8.5 8.5 0 1 0 11.1 11.1Z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg>';
  const button = document.createElement("button");
  button.type = "button";
  button.className = "head-theme";
  const dark = () => html.dataset.theme === "nebula";
  const paint = () => {
    const d = dark();
    button.innerHTML = d ? sun : moon;
    const label = d ? "Açık temaya geç" : "Koyu temaya geç";
    button.setAttribute("aria-label", label);
    button.title = label;
    button.setAttribute("aria-pressed", String(d));
    button.hidden = select.disabled;
  };
  button.addEventListener("click", () => {
    select.value = dark() ? "prizma" : "nebula";
    select.dispatchEvent(new Event("change"));
    paint();
  });
  select.hidden = true;
  select.after(button);
  paint();
  new MutationObserver(paint).observe(html, {attributes: true, attributeFilter: ["data-theme"]});
}
