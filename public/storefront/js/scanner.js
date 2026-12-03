(function () {
  "use strict";

  const dialog = document.getElementById("storefront-scanner");
  const status = dialog.querySelector("[data-scan-status]");
  let busy = false;

  async function openScanner() {
    if (dialog.open || busy) return;

    dialog.showModal();
    if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
      status.textContent = "Camera scanning requires HTTPS or localhost. You can type the HUID or label code in search.";
      return;
    }

    busy = true;
    status.textContent = "Starting camera…";
    let scanner;
    let started = false;
    let code = "";
    let closeScanner;

    try {
      const { Html5Qrcode } = await import(dialog.dataset.library);
      if (!dialog.open) return;

      scanner = new Html5Qrcode("storefront-scan-region");
      const closed = new Promise(function (resolve) {
        closeScanner = resolve;
        dialog.addEventListener("close", closeScanner, { once: true });
      });

      await scanner.start({ facingMode: "environment" }, {
        fps: 12,
        disableFlip: true,
        videoConstraints: { facingMode: "environment", width: { ideal: 1920 }, height: { ideal: 1080 } },
      }, function (value) {
        if (!dialog.open || code || !value.trim()) return;
        code = value.trim();
        dialog.close();
      }, function () {});
      started = true;
      if (dialog.open) {
        status.textContent = "Hold the barcode or QR label inside the camera view.";
        await closed;
      }
    } catch (error) {
      status.textContent = "Could not start the camera. Check camera permissions or type the HUID or label code in search.";
    } finally {
      dialog.removeEventListener("close", closeScanner);
      try {
        if (started) await scanner.stop();
        if (scanner) scanner.clear();
      } finally {
        busy = false;
        if (code) {
          const url = new URL(window.RJ_DATA.urls.shop, location.href);
          url.searchParams.set("scan", code);
          location.assign(url.href);
        }
      }
    }
  }

  document.querySelectorAll("[data-open-scanner]").forEach(function (button) {
    button.addEventListener("click", openScanner);
  });
})();
