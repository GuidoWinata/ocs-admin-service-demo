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
  let activeUpload = null;
  const errors = document.getElementById("upload-errors");
  const status = document.getElementById("upload-status");
  const label = document.getElementById("upload-label");
  const progress = document.getElementById("upload-progress");
  const button = upload.querySelector("button[type=submit]");
  const cancel = document.getElementById("upload-cancel");
  const token = () => upload.elements.namedItem("_token").value;
  const endpoint = upload.dataset.uploadUrl;
  const successUrl = upload.dataset.successUrl;
  const form = (values) => {
    const body = new FormData();
    body.append("_token", token());
    for (const [key, value] of Object.entries(values)) body.append(key, value);
    return body;
  };
  const fail = (message) => { errors.textContent = message; errors.hidden = false; };
  const sleep = (ms) => new Promise(resolve => setTimeout(resolve, ms));
  const display = (sent, total, detail) => {
    const percentage = Math.min(100, Math.floor(sent / total * 100));
    progress.value = percentage;
    label.textContent = detail || ("Mengunggah " + percentage + "%");
  };

  function request(path, body, onProgress, timeout = 55000) {
    return new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      xhr.open("POST", path);
      xhr.setRequestHeader("Accept", "application/json");
      xhr.timeout = timeout;
      if (onProgress) xhr.upload.addEventListener("progress", onProgress);
      const error = (message, code) => reject(Object.assign(new Error(message), {
        status: code, retryAfter: Number(xhr.getResponseHeader("Retry-After") || 0),
      }));
      xhr.addEventListener("load", () => {
        let data;
        try { data = JSON.parse(xhr.responseText); } catch {}
        if (xhr.status >= 200 && xhr.status < 300) {
          if (xhr.status === 204) return resolve({});
          if (data && typeof data === "object") return resolve(data);
          return error("Respons server tidak valid. Muat ulang halaman dan lanjutkan upload.", 502);
        }
        let message = data?.errors ? Object.values(data.errors).flat().join(" ") : data?.message;
        if (xhr.status === 419) message = "Sesi kedaluwarsa. Muat ulang halaman, lalu pilih kembali file yang sama.";
        if (xhr.status === 413) message = "Potongan file melebihi batas server.";
        error(message || ("Server mengembalikan HTTP " + xhr.status + "."), xhr.status);
      });
      xhr.addEventListener("error", () => error("Koneksi upload terputus.", 0));
      xhr.addEventListener("timeout", () => error("Waktu pengiriman potongan habis.", 408));
      xhr.send(body);
    });
  }

  function transient(error) {
    return [0, 408, 413, 423, 429, 499, 500, 502, 503, 504].includes(error.status);
  }

  async function retry(action, onRetry = () => {}) {
    for (let attempt = 0; ; attempt++) {
      try { return await action(); }
      catch (error) {
        if (!transient(error) || attempt >= 4) throw error;
        onRetry(error);
        const wait = Math.min(30000, Math.max(1000 * 2 ** attempt, (error.retryAfter || 0) * 1000));
        label.textContent = "Koneksi terganggu. Mencoba melanjutkan (" + (attempt + 1) + "/4)...";
        await sleep(wait);
      }
    }
  }

  function validateOffset(data, size) {
    if (!Number.isSafeInteger(data.offset) || data.offset < 0 || data.offset > size) {
      throw new Error("Progress upload server tidak valid.");
    }
    return data.offset;
  }

  upload.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (busy || !upload.reportValidity()) return;
    if (!endpoint || !successUrl) {
      fail("Konfigurasi URL upload tidak lengkap. Muat ulang halaman (Ctrl+F5) atau hubungi pengelola server.");
      return;
    }
    const installer = upload.elements.namedItem("installer").files[0];
    const signature = upload.elements.namedItem("signature").files[0];
    if (!installer || !signature) return;
    errors.hidden = true;
    if (installer.size < 68 || installer.size > 1073741824 || signature.size > 8192 || !signature.size) {
      fail("Installer maksimum 1 GiB dan signature maksimum 8 KiB. File tidak boleh kosong.");
      return;
    }
    const metadata = {
      version: upload.elements.namedItem("version").value,
      notes: upload.elements.namedItem("notes").value,
      size: installer.size, signature,
    };
    const controls = Array.from(upload.querySelectorAll("input:not([type=hidden]), textarea"));
    busy = true; button.disabled = true; cancel.disabled = true;
    controls.forEach(control => control.disabled = true);
    status.hidden = false;
    display(0, installer.size, "Memeriksa sesi upload...");
    try {
      const start = () => retry(() => request(endpoint, form(metadata)));
      let state = await start();
      if (state.completed) { window.location.assign(successUrl); return; }
      activeUpload = state.upload_id;
      if (typeof activeUpload !== "string" || !/^[0-9a-f-]{36}$/i.test(activeUpload)) throw new Error("ID upload tidak valid.");
      let offset = validateOffset(state, installer.size);
      let chunkSize = Math.min(1048576, Number(state.chunk_size) || 1048576);
      const base = endpoint + "/" + encodeURIComponent(activeUpload);
      display(offset, installer.size, offset ? "Melanjutkan upload dari " + Math.floor(offset / installer.size * 100) + "%" : undefined);

      while (offset < installer.size) {
        const result = await retry(() => {
          const end = Math.min(offset + chunkSize, installer.size);
          const body = form({offset, chunk: installer.slice(offset, end)});
          return request(base + "/chunk", body, event => {
            if (event.lengthComputable) display(offset + Math.floor((end - offset) * event.loaded / event.total), installer.size);
          });
        }, () => { chunkSize = Math.max(65536, Math.floor(chunkSize / 2)); });
        const next = validateOffset(result, installer.size);
        if (next <= offset) throw new Error("Progress belum bertambah. Klik upload lagi untuk menyinkronkan.");
        offset = next;
        display(offset, installer.size);
      }
      display(installer.size, installer.size, "Memverifikasi signature dan menyimpan draft...");
      let result;
      try {
        result = await retry(() => request(base + "/complete", form({}), null, 180000));
      } catch (error) {
        if (error.status !== 404 && !transient(error)) throw error;
        result = await start();
      }
      if (!result.completed) throw new Error("Verifikasi belum selesai. Klik upload lagi untuk melanjutkan.");
      activeUpload = null;
      window.location.assign(successUrl);
    } catch (error) {
      fail(error.message + " Klik Upload sebagai draft lagi untuk melanjutkan dengan file yang sama.");
      label.textContent = error.status === 422 ? "Upload ditolak. Periksa pesan validasi." : "Upload belum selesai. Pilih file yang sama untuk mencoba melanjutkan.";
    } finally {
      busy = false;
      button.disabled = false;
      controls.forEach(control => control.disabled = false);
      cancel.hidden = !activeUpload;
      cancel.style.display = activeUpload ? "" : "none";
      cancel.disabled = !activeUpload;
    }
  });

  cancel.addEventListener("click", async () => {
    if (busy || !activeUpload || !window.confirm("Hapus progress upload sementara ini?")) return;
    busy = true;
    cancel.disabled = true;
    button.disabled = true;
    try {
      await retry(() => request(endpoint + "/" + encodeURIComponent(activeUpload) + "/cancel", form({})));
      activeUpload = null;
      status.hidden = true;
      errors.hidden = true;
    } catch (error) {
      if (error.status === 404 || error.status === 410) {
        activeUpload = null; status.hidden = true; errors.hidden = true;
      } else {
        fail(error.message);
      }
    } finally {
      cancel.hidden = !activeUpload;
      busy = false;
      cancel.style.display = activeUpload ? "" : "none";
      cancel.disabled = !activeUpload;
      button.disabled = false;
    }
  });
}
