document.querySelectorAll("[data-copy]").forEach((button) => {
  button.addEventListener("click", async () => {
    const input = document.getElementById(button.dataset.copy);
    if (!(input instanceof HTMLInputElement)) return;
    try {
      await navigator.clipboard.writeText(input.value);
      button.textContent = "Disalin";
      setTimeout(() => { button.textContent = "Salin"; }, 1800);
    } catch { input.focus(); input.select(); button.textContent = "Ctrl+C"; }
  });
});
document.querySelectorAll("form[data-confirm]").forEach((form) => {
  form.addEventListener("submit", (event) => {
    if (!window.confirm(form.dataset.confirm)) event.preventDefault();
  });
});
const upload = document.getElementById("release-upload");
if (upload instanceof HTMLFormElement) {
  let busy = false;
  upload.addEventListener("submit", (event) => {
    event.preventDefault();
    if (busy || !upload.reportValidity()) return;
    const errors = document.getElementById("upload-errors");
    const status = document.getElementById("upload-status");
    const label = document.getElementById("upload-label");
    const progress = document.getElementById("upload-progress");
    const button = upload.querySelector("button[type=submit]");
    const installer = upload.elements.namedItem("installer").files[0];
    const signature = upload.elements.namedItem("signature").files[0];
    const fail = (message) => { errors.textContent = message; errors.hidden = false; };
    errors.hidden = true;
    if (installer.size > 1073741824 || signature.size > 8192) {
      fail("Installer maksimum 1 GiB dan signature maksimum 8 KiB."); return;
    }
    busy = true; button.disabled = true; status.hidden = false;
    progress.value = 0; label.textContent = "Mengunggah…";
    const request = new XMLHttpRequest();
    request.open("POST", upload.action);
    request.setRequestHeader("Accept", "application/json");
    request.timeout = 3600000;
    request.upload.addEventListener("progress", (event) => {
      if (!event.lengthComputable) return;
      const percentage = Math.round(event.loaded / event.total * 100);
      progress.value = percentage;
      label.textContent = percentage === 100 ? "Memverifikasi signature dan menyimpan draft…" : "Mengunggah " + percentage + "%";
    });
    request.addEventListener("load", () => {
      if (request.status >= 200 && request.status < 300) { window.location.assign(upload.dataset.successUrl); return; }
      let message = "Upload gagal. Periksa koneksi dan batas upload server, lalu coba lagi.";
      if (request.status === 419) message = "Sesi kedaluwarsa. Muat ulang halaman dan login kembali.";
      if (request.status === 413) message = "Berkas melebihi batas upload PHP atau web server.";
      try { const data = JSON.parse(request.responseText); message = data.errors ? Object.values(data.errors).flat().join(" ") : (data.message || message); } catch {}
      fail(message);
    });
    request.addEventListener("error", () => fail("Koneksi terputus saat upload. Periksa daftar versi sebelum mencoba kembali."));
    request.addEventListener("timeout", () => fail("Upload melewati batas waktu. Periksa daftar versi sebelum mencoba kembali."));
    request.addEventListener("loadend", () => { busy = false; button.disabled = false; status.hidden = true; });
    request.send(new FormData(upload));
  });
}
