(() => {
  document.querySelectorAll("form[data-confirm]").forEach((form) => {
    form.addEventListener("submit", (event) => {
      if (!window.confirm(form.dataset.confirm || "Fortfahren?")) event.preventDefault();
    });
  });
  // Show the current value of a slider (e.g. the live visuals' microphone sensitivity) while dragging.
  document.querySelectorAll("output[data-range-output]").forEach((output) => {
    const input = document.getElementById(output.dataset.rangeOutput);
    if (!input) return;
    const unit = output.textContent.replace(/^[\d.]+\s*/, "");
    input.addEventListener("input", () => { output.textContent = `${input.value} ${unit}`.trim(); });
  });
  // Print button on the running order page (print.php); inline handlers are blocked by the CSP.
  document.querySelectorAll("[data-print]").forEach((button) => {
    button.addEventListener("click", () => window.print());
  });
})();
