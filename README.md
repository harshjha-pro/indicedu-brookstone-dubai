# INDICEDU x Brookstone Institute of Global Studies (Dubai)

Landing page and live enquiry portal for **INDICEDU x Brookstone Institute of Global Studies (BIGS), Dubai**.

## Overview

- **`index.html`** — 11-section landing page covering programmes, Dubai campus advantages, curriculum, fees & certifications, and admissions CTAs.
- **`enquiry.html`** — Dedicated admissions enquiry portal that submits leads to `/api/enquiry` and syncs them live to Google Sheets.
- **`server.py`** — Lightweight Python 3 `ThreadingHTTPServer` serving static files on `http://127.0.0.1:8090`, exposing `/api/health` and `/api/enquiry`, and appending enquiry rows to the `Enquiries` tab via `gsheets`.
- **`assets/`** — Custom stylesheet (`assets/styles.css`) and local visual assets (`assets/images/`).

## Tech Stack

- **Frontend:** HTML5, CSS3, Vanilla JS (with Google Fonts & Lucide icons)
- **Backend:** Python 3 `ThreadingHTTPServer` (`server.py`)
- **Lead Tracking:** `gsheets` CLI syncing enquiries to Google Sheets

## Running Locally

```bash
python server.py
```

Then open:
- Landing page: `http://127.0.0.1:8090/`
- Enquiry portal: `http://127.0.0.1:8090/enquiry.html`
