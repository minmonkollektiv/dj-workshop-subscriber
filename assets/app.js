(() => {
  document.querySelectorAll("form[data-confirm]").forEach((form) => {
    form.addEventListener("submit", (event) => {
      const fallback = document.documentElement.dataset.confirmFallback || "";
      if (!window.confirm(form.dataset.confirm || fallback)) event.preventDefault();
    });
  });
  // Show the current value of a slider (e.g. the live visuals' microphone sensitivity) while dragging.
  document.querySelectorAll("output[data-range-output]").forEach((output) => {
    const input = document.getElementById(output.dataset.rangeOutput);
    if (!input) return;
    const unit = output.textContent.replace(/^[\d.]+\s*/, "");
    input.addEventListener("input", () => { output.textContent = `${input.value} ${unit}`.trim(); });
  });
  // Mail settings: the SMTP fields do not apply to PHP mail(), so they are disabled while it is selected.
  document.querySelectorAll("select[data-mail-method]").forEach((select) => {
    const fields = select.form ? select.form.querySelectorAll("[data-smtp-only]") : [];
    const update = () => { fields.forEach((field) => { field.disabled = select.value === "mail"; }); };
    select.addEventListener("change", update);
    update();
  });
  // Print button on the running order page (print.php); inline handlers are blocked by the CSP.
  document.querySelectorAll("[data-print]").forEach((button) => {
    button.addEventListener("click", () => window.print());
  });
})();
