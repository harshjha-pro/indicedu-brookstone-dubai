import datetime
import json
import mimetypes
import subprocess
import tempfile
import threading
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlparse

BASE_DIR = Path(__file__).resolve().parent
SPREADSHEET_ID = "1PMsCPgg7ddb5Od8zzVsIEoje_6eicTNNLx2AcLHiyBc"
SHEET_URL = f"https://docs.google.com/spreadsheets/d/{SPREADSHEET_ID}/edit"
LOCK = threading.Lock()


def append_enquiry_to_sheet(payload: dict) -> str:
    now = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    enq_id = f"BIGS-{uuid.uuid4().hex[:6].upper()}"
    phone_raw = payload.get("phone", "").strip()
    if phone_raw.startswith(("+", "=", "-", "@")):
        phone_raw = "'" + phone_raw
    row = [
        now,
        enq_id,
        payload.get("full_name", "").strip(),
        payload.get("email", "").strip(),
        phone_raw,
        payload.get("city", "").strip(),
        payload.get("intake", "Jan 2027").strip(),
        payload.get("specialisation", "").strip(),
        "New",
        payload.get("priority", "Medium").strip() or "Medium",
        payload.get("source", "Enquiry Page").strip() or "Enquiry Page",
        payload.get("notes", "").strip(),
    ]
    batch = [{"op": "append", "range": "Enquiries!A1", "data": [row]}]
    with LOCK:
        with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False, encoding="utf-8") as tf:
            json.dump(batch, tf, ensure_ascii=False)
            tmp_path = tf.name
        try:
            cmd = f'gsheets mutate batch {SPREADSHEET_ID} -f "{tmp_path}"'
            res = subprocess.run(cmd, shell=True, capture_output=True, text=True, timeout=30)
            if res.returncode != 0:
                raise RuntimeError(res.stderr.strip() or res.stdout.strip() or "gsheets append failed")
        finally:
            Path(tmp_path).unlink(missing_ok=True)
    return enq_id


class Handler(BaseHTTPRequestHandler):
    def _send_json(self, code: int, data: dict):
        body = json.dumps(data, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        parsed = urlparse(self.path)
        if parsed.path == "/api/health":
            return self._send_json(200, {"ok": True, "spreadsheet_id": SPREADSHEET_ID, "sheet_url": SHEET_URL})

        rel = parsed.path.lstrip("/") or "index.html"
        target = (BASE_DIR / rel).resolve()
        if not str(target).startswith(str(BASE_DIR)) or not target.is_file():
            self.send_error(404, "Not Found")
            return
        ctype, _ = mimetypes.guess_type(str(target))
        data = target.read_bytes()
        self.send_response(200)
        self.send_header("Content-Type", ctype or "application/octet-stream")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_POST(self):
        parsed = urlparse(self.path)
        if parsed.path != "/api/enquiry":
            return self._send_json(404, {"ok": False, "error": "Unknown endpoint"})
        try:
            length = int(self.headers.get("Content-Length", "0"))
            raw = self.rfile.read(length).decode("utf-8")
            payload = json.loads(raw)
        except Exception:
            return self._send_json(400, {"ok": False, "error": "Invalid JSON payload"})

        required = ["full_name", "email", "phone"]
        missing = [k for k in required if not str(payload.get(k, "")).strip()]
        if missing:
            return self._send_json(400, {"ok": False, "error": f"Missing required fields: {', '.join(missing)}"})

        try:
            enq_id = append_enquiry_to_sheet(payload)
            return self._send_json(200, {"ok": True, "enquiry_id": enq_id, "sheet_url": SHEET_URL})
        except Exception as exc:
            return self._send_json(500, {"ok": False, "error": str(exc)})


if __name__ == "__main__":
    server = ThreadingHTTPServer(("127.0.0.1", 8090), Handler)
    print("IndicEdu Brookstone Dubai server running at http://127.0.0.1:8090")
    server.serve_forever()
