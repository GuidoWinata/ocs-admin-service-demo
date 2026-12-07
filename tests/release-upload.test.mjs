import { readFileSync } from "node:fs";
import { runInNewContext } from "node:vm";
import assert from "node:assert/strict";
import test from "node:test";

const source = readFileSync(new URL("../public/release-admin.js", import.meta.url), "utf8");
const id = "f93ea55a-87b1-4b58-9d31-d4f6fc426097";

function browser({ initialOffset = 0, dropChunkResponse = false, dropCompleteResponse = false, missingUploadUrl = false } = {}) {
  const bytes = new Uint8Array(2 * 1048576 + 37);
  const installer = new Blob([bytes]);
  const signature = new Blob(["test signature"]);
  const controls = {
    version: { value: "1.0.4" }, notes: { value: "Test" }, installer: { files: [installer] },
    signature: { files: [signature] }, _token: { value: "csrf" },
  };
  const element = () => ({ hidden: true, disabled: false, textContent: "", style: {},
    addEventListener(name, callback) { this[name] = callback; } });
  const button = element();
  const elements = Object.fromEntries(["upload-errors", "upload-status", "upload-label", "upload-progress", "upload-cancel"]
    .map(name => [name, element()]));
  class HTMLFormElement {
    dataset = { uploadUrl: missingUploadUrl ? undefined : "/releases/uploads", successUrl: "/releases" };
    elements = { namedItem: name => controls[name] };
    addEventListener(name, callback) { this[name] = callback; }
    reportValidity() { return true; }
    querySelector() { return button; }
    querySelectorAll() { return Object.values(controls).filter(item => item !== controls._token); }
  }
  const upload = new HTMLFormElement();
  elements["release-upload"] = upload;
  const requests = [];
  let offset = initialOffset, completed = false, redirected = null, chunkFailed = false, completeFailed = false;
  class XMLHttpRequest {
    listeners = {};
    upload = { addEventListener() {} };
    open(method, path) { this.path = path; assert.equal(method, "POST"); }
    setRequestHeader() {}
    getResponseHeader() { return null; }
    addEventListener(name, callback) { this.listeners[name] = callback; }
    respond(status, data) {
      this.status = status;
      this.responseText = JSON.stringify(data);
      this.listeners.load();
    }
    send(body) {
      assert.equal(body.get("_token"), "csrf");
      const path = this.path;
      requests.push({ path, offset: body.get("offset") === null ? null : Number(body.get("offset")),
        size: body.get("chunk")?.size ?? null });
      if (path.endsWith("/chunk")) {
        const previous = Number(body.get("offset"));
        const chunk = body.get("chunk");
        assert.ok(chunk.size <= 1048576);
        assert.ok(!body.has("installer"));
        if (previous === offset) offset += chunk.size;
        if (dropChunkResponse && !chunkFailed) {
          chunkFailed = true;
          this.status = 0;
          this.listeners.error();
          return;
        }
        this.respond(200, { offset });
      } else if (path.endsWith("/complete")) {
        if (completed) return this.respond(404, { message: "Not found" });
        assert.equal(offset, installer.size);
        completed = true;
        if (dropCompleteResponse && !completeFailed) {
          completeFailed = true;
          this.status = 0;
          this.listeners.error();
          return;
        }
        this.respond(200, { completed: true, offset });
      } else if (path === "/releases/uploads") {
        assert.equal(Number(body.get("size")), installer.size);
        assert.ok(!body.has("installer"));
        this.respond(200, { completed, upload_id: id, offset, chunk_size: 1048576 });
      } else {
        throw new Error("Unexpected request: " + path);
      }
    }
  }
  const context = {
    document: { getElementById: name => elements[name], querySelectorAll: () => [] },
    HTMLFormElement, XMLHttpRequest, FormData,
    window: { location: { assign: value => { redirected = value; } }, confirm: () => true },
    setTimeout: callback => { callback(); },
  };
  runInNewContext(source, context);
  return {
    async submit() { await upload.submit({ preventDefault() {} }); },
    requests, installer, elements,
    get offset() { return offset; },
    get redirected() { return redirected; },
  };
}

test("retry shrinks the chunk and trusts the server offset after a lost response", async () => {
  const app = browser({ dropChunkResponse: true });
  await app.submit();
  const chunks = app.requests.filter(r => r.path.endsWith("/chunk"));
  assert.equal(chunks[0].offset, 0);
  assert.equal(chunks[0].size, 1048576);
  assert.equal(chunks[1].offset, 0);
  assert.equal(chunks[1].size, 524288);
  assert.equal(chunks[2].offset, 1048576);
  assert.equal(app.offset, app.installer.size);
  assert.equal(app.redirected, "/releases");
  assert.equal(app.elements["upload-errors"].hidden, true);
});

test("reselection resumes from confirmed bytes and completion retry does not create a second release", async () => {
  const app = browser({ initialOffset: 1048576, dropCompleteResponse: true });
  await app.submit();
  const chunks = app.requests.filter(r => r.path.endsWith("/chunk"));
  assert.equal(chunks[0].offset, 1048576);
  assert.equal(app.requests.filter(r => r.path === "/releases/uploads").length, 2);
  assert.equal(app.offset, app.installer.size);
  assert.equal(app.redirected, "/releases");
  assert.equal(app.elements["upload-errors"].hidden, true);
});

test("missing upload URL fails locally without sending a request to undefined", async () => {
  const app = browser({ missingUploadUrl: true });
  await app.submit();
  assert.equal(app.requests.length, 0);
  assert.equal(app.elements["upload-errors"].hidden, false);
  assert.match(app.elements["upload-errors"].textContent, /Konfigurasi URL upload/);
});
