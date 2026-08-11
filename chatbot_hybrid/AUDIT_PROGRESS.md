# Audit Progress — Chatbot Academy Next Top Model

> **Dokumen ini WAJIB self-contained.** Ditulis dengan asumsi pembaca adalah sesi
> Claude Code baru tanpa akses ke histori chat sesi-sesi sebelumnya — hanya
> punya akses ke file ini, `git log`, dan kode di repo. Semua klaim di sini
> sudah diverifikasi lewat eksekusi nyata (regression suite dan/atau `/chat`
> langsung), bukan cuma pembacaan kode.

---

## 1. Konteks Project

**Academy Next Top Model** — website akademi modeling. Dua komponen utama:
- **Backend Laravel/PHP** (root repo: `app/`, `routes/`, dll.) — sistem talent, portofolio, admin, dll. Di luar scope dokumen ini.
- **Chatbot Python/Flask** (`chatbot_hybrid/`) — chatbot hybrid yang menjawab pertanyaan seputar akademi (jadwal, syarat daftar, program, dll.) dan data model/talent (lewat DB MySQL langsung atau Laravel API sebagai fallback).

**Arsitektur chatbot** (`chatbot_hybrid/app.py`, endpoint utama `/chat`), urutan lapisan deteksi (ringkas):
1. Multi-intent primary check (`is_multi_intent_query`/`handle_multi_intent`)
2. Exact QA (`EXACT_QA` dict, dibangun dari `KNOWLEDGE_QUERY_ALIASES`)
3. Academy Knowledge (`retrieve_academy_topic_reply()` — pakai `modules/knowledge_retriever.py` untuk ranking field per-intent, config-driven dari `data/academy_enhanced.json`)
4. RapidFuzz fuzzy matching (typo tolerance untuk Exact QA)
5. Sensitive keyword detection
6. Layer 4 — Dynamic Query: `is_model_count/list/recommendation/status_query()` → DB/Laravel API real-time
7. Naive Bayes classifier (`nb_model`/`tfidf_vectorizer`, 10 kelas terlatih) + NLU Engine (`modules/nlu_engine.py` — Context Memory, Clarification, Dynamic Response Generator)
8. Static intents dictionary
9. FAQ matching
10. AI Fallback terakhir — OpenAI (`smart_llm_fallback()`)

**Kenapa audit ini dimulai:** user menilai chatbot "bodoh" — jawaban generik meski pertanyaan spesifik, filter (kategori/kota/usia/status) sering diabaikan, banyak query nyasar ke intent yang salah, dan beberapa fallback gagal secara senyap tanpa log.

---

## 2. Guardrail yang BERLAKU SEPANJANG SESI

**Jangan pernah dilanggar tanpa izin eksplisit dari user untuk kasus spesifik yang sedang dikerjakan:**

- **`modules/response_orchestrator.py`** — logic-nya (urutan prioritas, algoritma penggabungan section, deduplikasi, closing style) dilindungi sejak awal. **Sejak Tahap 4**, user memberi izin mengubah NAMA/STRING intent di file ini (menambah entry ke `INTENT_PRIORITY`/`SECTION_LABELS`, dsb.) — tapi logic inti tetap tidak boleh diubah tanpa izin baru.
- **TF-IDF / Naive Bayes** (`nb_model`, `tfidf_vectorizer`, apa pun di `nlp_pipeline/`) — tidak boleh diubah.
- **Preprocessing** — tidak boleh diubah.
- **Context Memory** (`ConversationMemory` class, `modules/nlu_engine.py`) — dilindungi. **Pengecualian tunggal**: `resolve_reference()`'s penanganan kata "itu" (lihat §3, fix reference-resolution) — disetujui eksplisit per-kasus, TIDAK berarti seluruh `ConversationMemory`/`current_topic` tracking terbuka untuk diubah bebas.
- **Clarification Engine** (`build_clarification`/`build_clarification_question`, `modules/nlu_engine.py`) — tidak boleh diubah.
- **`data/academy_enhanced.json` / `data/faq.json`** — tidak boleh diubah tanpa izin eksplisit PER KASUS (bukan blanket permission). Setiap kali mau ubah isi, tunjukkan diff dulu, tunggu approval.
- **Jangan membuat modul Python baru** tanpa izin eksplisit.

**Pola kerja WAJIB untuk setiap perubahan:**
1. Audit dulu (root cause + rencana perbaikan) → tampilkan ke user, JANGAN ubah kode dulu.
2. Tunggu approval eksplisit.
3. Terapkan.
4. Verifikasi: regression suite (`regression_suite.py --ignore-wrapper --compare-against ...`) **DAN** live `/chat` untuk kasus spesifik yang diperbaiki.
5. Commit **terpisah per perubahan** — JANGAN gabung banyak perubahan jadi satu commit besar (supaya bisa di-rollback parsial kalau perlu).

**Kalau menemukan "fix kelihatan benar tapi ada jalur lain yang belum terbukti"** (pernah terjadi di Batch 2 — lihat §3) → **STOP untuk kasus itu, laporkan detail ke user, jangan diam-diam diselesaikan sendiri**. Boleh tetap lanjut ke pekerjaan LAIN yang tidak terkait.

---

## 3. Riwayat lengkap batch/tahap yang SUDAH SELESAI

### Tahap 1 (sesi sebelumnya, sebelum histori yang terekam di sesi ini)
Sesi awal yang melakukan dedup/dead-code awal dan menetapkan guardrail di atas. **Tidak ada commit git spesifik untuk Tahap 1** — `chatbot_hybrid/` seluruhnya masih *untracked* sampai Batch 1 (commit `f9d5235`) pertama kali menambahkannya ke git. Detail teknis Tahap 1 tidak terekam di sesi ini; yang terwariskan adalah guardrail-nya (§2) dan pola kerja audit→approval→eksekusi.

### Tahap 2 — Audit Retrieval Layer (read-only)
Audit menyeluruh 94 query (50 natural language + 44 nama model asli dari DB) lewat `/chat` sungguhan. Menemukan **10 bug** (BUG-1 s/d BUG-10) di fungsi-fungsi: `extract_model_filters()`, `apply_model_filters()`, `is_model_count/list/status/recommendation_query()`, `_score_field()`/`select_knowledge_answer()` (`modules/knowledge_retriever.py`), dan konfirmasi dead code `detect_multi_intent()`/`process_multi_intent()`. Tidak ada kode diubah di tahap ini — murni laporan. 94 query ini menjadi basis `regression_suite.py`.

### Batch 1 — commit `f9d5235`
- **BUG-1**: `is_model_list_query()` mencuri query bernama-orang+status-adjective (mis. "apakah model Sabrina masih aktif") jadi list dump, bukan status lookup.
- **BUG-2**: kata kategori (anak/remaja) dalam nama collision (mis. "status model anak") dicuri ke list walau prefix "status model" eksplisit.
- **BUG-4**: `is_model_recommendation_query()` tidak menangkap infleksi "-kan" ("rekomendasikan"), query jatuh ke status-regex-fallback yang salah menganggap seluruh kalimat sebagai nama.
- Fix: exclusion `bernama|nama|status model|cek model` diterapkan konsisten + token-guard nama vs `_MODEL_NON_NAME_TOKENS` di `is_model_list_query()`; regex toleransi infleksi di `is_model_recommendation_query()`.
- Hasil verifikasi: 44 nama model asli diuji ulang (0 fail), regression suite 94 query dijalankan (baseline awal, sebelum ada file baseline JSON persisten).

### Batch 2 — commit `ae931d0`
- **BUG-3**: kondisi truthy di `is_model_list_query()` tidak menyertakan `unavailable_only`/`age_min`, jadi query filter usia/unavailable jatuh ke NB/clarification.
- **BUG-10**: `normalize_text()` menghapus tanda hubung SEBELUM regex usia jalan, jadi "usia 10-15" kehilangan batas atas (`age_max` ikut jadi 10).
- **Catatan penting (contoh "STOP, laporkan" yang berhasil)**: fix pertama (preservasi hyphen via parameter `message` bukan `msg`) TERBUKTI TIDAK CUKUP saat diuji lewat `/chat` sungguhan — `chat()`'s ternary memilih `processed_message` yang sudah rusak duluan di level atas `chat()`. Fix final dipindah SEPENUHNYA ke dalam `extract_model_filters()` — tambahkan fallback regex kedua yang mengenali "dua angka berurutan setelah usia/umur" (hasil degradasi dari hyphen yang sudah dihapus), sehingga robust terlepas dari siapa pemanggilnya.
- Hasil verifikasi: "model usia 10-15" sekarang benar 13 model (bukan 1), regression 0 regresi.

### Batch 3 — commit `7356067`
- **BUG-5**: `_score_field()`'s soft-match fallback (di `modules/knowledge_retriever.py`) meloloskan field spesifik yang TIDAK match keyword literal apa pun, sehingga "jadwal kelas" (harusnya jawaban jadwal) malah dapat jawaban lokasi.
- **Temuan tambahan penting**: blast radius jauh lebih luas dari 1 field — scan seluruh `knowledge_fields` config menemukan pola rentan yang sama di 8 intent (20 field total): `schedule_info`, `registration_requirements`, `registration_steps`, `contact_admin`, `programs_info`, `about_academy`, `photo_upload`, `homepage_info`. `become_model_info` sendirian sudah "aman" karena semua field-nya sejak awal `strict_keywords: true`.
- Fix: tambahkan `"strict_keywords": true` ke 20 field tersebut (config-only, TIDAK mengubah `_score_field()`'s logic/isi konten apa pun). Diverifikasi: diff hanya berisi baris `strict_keywords` (dibuktikan lewat diff manual, karena file belum pernah di-git-track sebelumnya sehingga `git diff` tidak berguna untuk ini).
- Hasil verifikasi: 2 kasus negative (BUG-5 asli) fixed, 30 kasus positive paraphrase alami diuji — 27/30 OK, 3 gagal tapi SEMUA pre-existing (bukan regresi baru — lihat §5).

### Batch 4 — commit `396cfe9`, `a599ee6`, `22c982c`
- **BUG-6** (`396cfe9`): `is_model_count_query()`'s trigger "berapa" terlalu luas, menangkap "usia berapa saja model yang terdaftar" (nanya rentang usia) sebagai count query. Fix: "berapa" dipersempit jadi harus berdekatan dengan "model" (regex `\bberapa\s+(banyak\s+)?model\b`); "jumlah"/"total" tetap longgar (jarang ambigu).
- **BUG-9** (`a599ee6`): `chat()`'s wrapper hardcode `confidence: 0.95` untuk SEMUA hasil model_count/list/status/recommendation, termasuk kasus "tidak ditemukan"/"DB tidak terjangkau". Fix: setiap handler (`handle_model_count/list/status/recommendation`) sekarang mengembalikan `confidence` sendiri (0.95 sukses, 0.6 valid-tapi-kosong, 0.3 DB tidak terjangkau); `chat()` pakai `result.get("confidence", 0.95)`.
- **Dead code cleanup** (`22c982c`): `detect_multi_intent()`/`process_multi_intent()` (110 baris) dihapus — dikonfirmasi 0% reachable (0 caller di seluruh codebase, 0 eksekusi lewat trace runtime dengan monkey-patch instrumentation terhadap 8 query yang sengaja dirancang memicunya).
- **BUG-7 — TIDAK diperbaiki, kembali ke backlog**: percobaan fix (tambah "remaja"/"anak"/"kids"/"teens" ke `DOMAIN_VOCAB` typo-corrector) TERBUKTI TIDAK BEKERJA saat diuji — `QRatio("romaja","remaja") = 83.33`, di bawah `TYPO_CORRECTION_THRESHOLD = 88`. Root cause 2 lapis (kosakata hilang + threshold ambang terlalu ketat), belum diperbaiki, lihat §5.
- **BUG-8 — sengaja ditunda**: rekomendasi berdasar tema (mis. "hijab") tidak difilter sama sekali, butuh keputusan bisnis dulu.

### Tahap 4 — Sinkronisasi Nama Intent — commit `8ba010c`, `f34b1ba`, `ea64e42`
Audit lintas 4 sumber: `data/label_mapping.json`, `modules/response_orchestrator.py`, `app.py`, `modules/nlu_engine.py`.
- **Temuan kunci**: `label_mapping.json` (26 label) **BUKAN** sumber kebenaran nyata — model ML yang sedang berjalan (`nb_model.classes_`) hanya punya **10 kelas asli**: `become_model_info, gratitude, greeting, homepage_info, location_info, model_info, program_info, registration_info, sensitive_intent, technical_support`. `label_mapping.json` cuma dipakai endpoint informasional `GET /intents`, tidak memengaruhi routing/jawaban.
- **`8ba010c`**: tambah `"registration_info"` ke `INTENT_PRIORITY`/`SECTION_LABELS` (`response_orchestrator.py`) — sebelumnya intent ini (kelas NB asli) tidak punya label section, akan fallback ke title-case bahasa Inggris kalau pernah muncul di jawaban multi-intent.
- **`f34b1ba`**: tambah alias `"program_info": "programs_info"` ke `DEFAULT_ALIAS_MAP` (`modules/knowledge_retriever.py`) — sebelumnya NB yang memprediksi `program_info` (singular, kelas asli) TIDAK PERNAH ter-canonicalize ke `programs_info` (plural, yang punya `knowledge_fields` config lengkap), sehingga selalu dapat jawaban generik satu variant, tidak pernah mendapat manfaat fix BUG-5. Diverifikasi before/after: query spesifik ("catwalk basic itu apa") yang di-route lewat `intent=program_info` sekarang dapat jawaban field-spesifik, bukan generik.
- **`ea64e42`**: komentar (comment-only) di atas entry `otp_help`/`login_help` di `INTENT_PRIORITY` mendokumentasikan bahwa keduanya tidak terjangkau (`is_technical_support_query()` di app.py hanya pernah menghasilkan intent generik `technical_support`, tidak pernah `otp_help`/`login_help`) — sengaja TIDAK dihapus, mungkin placeholder untuk fitur granular masa depan.
- Backlog dari tahap ini: `about_academy` juga hilang dari `ordered_checks` (kemudian diperbaiki di Grup D, lihat di bawah), `technical`/`join_registration_info` stale di `label_mapping.json` (won't-fix, dampak nol).

### Tahap 5 — Logging OpenAI Fallback — commit `20619d4`
Audit `smart_llm_fallback()` (app.py, dipanggil dari `chat()` sebagai lapisan fallback PALING TERAKHIR).
- **Temuan**: 2 jalur kegagalan senyap — (a) `openai_client` None (key kosong/invalid) → 100% tanpa log sama sekali; (b) API call gagal (auth/timeout/dll.) → ADA `print()` tapi bare/tidak terstruktur, DAN pesan error dari OpenAI SDK terbukti membawa **fragmen API key** (mis. `sk-test-***...0000`) yang ikut ke-print apa adanya — risiko kebocoran key ke log.
- **Temuan tambahan**: `.env` punya `GEMINI_API_KEY` tapi **TIDAK ADA satu baris kode pun** yang memakainya — dead config, tidak ada fallback OpenAI→Gemini yang nyata. Juga ditemukan 3 blok inisialisasi `openai_client` yang saling menimpa (blok terakhir, app.py:842-847, menghapus validasi `.startswith("sk-")` dari blok kedua) — diberi komentar (comment-only), tidak diperbaiki.
- Fix (`20619d4`): `logging.info/warning/error` terstruktur untuk attempt/sukses/gagal, klasifikasi jenis error via `isinstance` terhadap exception class resmi `openai` SDK (auth/rate_limit/timeout/network/other), fungsi `_redact_secrets()` (regex `sk-[...]` → `[REDACTED]`) diterapkan ke SEMUA pesan error sebelum di-log. **Return value ke user tidak berubah sama sekali** (dibuktikan before/after).
- Fix tambahan wajib: `import openai` (module, bukan cuma `from openai import OpenAI`) ditambahkan karena ternyata belum pernah di-import padahal dibutuhkan untuk `isinstance` check.

### Audit "Informasi Academy" (11 query dari spec asli project, ditemukan manual oleh user)

**Grup A — about_academy field-specific:**
- **#1** ("Apa itu Academy Next Top Model?") — commit `99f1844`. Root cause: bug SISTEMIK di `ConversationMemory.resolve_reference()` (`modules/nlu_engine.py`) — kata "itu" SELALU disubstitusi ke `{active_topic}` tanpa cek gramatikal (termasuk dalam idiom "apa itu X" yang non-anaforik), dan `current_topic` default paksa ke `"pendaftaran"` kalau sesi baru. Terbukti 100% (7/7 variasi uji rusak) di sesi baru. Fix di-scope KHUSUS ke pronoun "itu" (skip substitusi kalau match `\bapa itu\b`, ATAU kalau `current_topic` masih `None`) — 6 entry `REFERENCE_MAP` lain tidak disentuh (lihat §5 untuk 5 entry yang berbagi bug serupa tapi belum diperbaiki).
- **#2/#4** ("bergerak di bidang apa"/"berdiri sejak kapan") — commit `a097e3a`. Root cause: field `since`/`field` di `knowledge_fields.about_academy` sudah benar ROUTING-nya (menang sesuai query), tapi tidak punya `source`+`template` sendiri (pola yang sudah benar di `schedule_info.day`/`.time`) — malah reuse pool 3-variant umum, jadi jawaban selalu campur dengan info tahun. Fix: tambah `academy_info.founded_year: 2015` (data baru) + `source`/`template` di kedua field; `academy_info.industry` (sudah ada) dipakai langsung untuk field "field". `response_key`/`variant_filter_keywords` lama SENGAJA dipertahankan sebagai fallback (bukan dihapus, beda dari pola asli schedule_info tapi lebih aman).
- **#5** ("apa tujuan") — commit `b494939`. Root cause: field "tujuan"/"purpose" TIDAK PERNAH ADA sama sekali. Fix: field baru `id="purpose"` (`strict_keywords: true` sejak awal), data baru `academy_info.purpose`, isolasi penuh dari pool `responses.about_academy` (tidak numpang di variant shared, supaya tidak berisiko mengubah field "full" yang sudah benar).

**Grup B — registration_steps field-specific:** commit `38128fa`. Root cause: BUKAN soal `_score_field`/strict_keywords — 2 baris di `KNOWLEDGE_QUERY_ALIASES` (app.py) salah target (`registration_requirements` seharusnya `registration_steps`) untuk query "apakah pendaftaran bisa online" dan "setelah daftar langkah selanjutnya apa". Ini jalur Exact QA yang SAMA SEKALI bypass sistem `knowledge_fields`. Fix 2 baris + audit MENYELURUH ~96 entry `KNOWLEDGE_QUERY_ALIASES` lain (tidak ditemukan mismatch lain).

**Grup C — become_model_info ya/tidak:** commit `16aba17`. Hipotesis awal (strict_keywords menyebabkan gagal) **TIDAK TERBUKTI** — ketiga query uji (#8/#9/#10) semuanya hard-match keyword "jadi model"/"menjadi model" dengan benar. Root cause sebenarnya: `responses.become_model_info` cuma punya 1 variant (5-langkah panjang), tidak ada variant singkat untuk pertanyaan ya/tidak. Fix: tambah 1 variant baru + field `can_help_confirmation` (keyword frasa "apakah/bisakah bisa/dapat membantu/bantu", `strict_keywords: true`) dengan `variant_filter_keywords` untuk isolasi pool — field `full` JUGA diberi `variant_filter_keywords` supaya 2 pool terpisah total (tidak bergantung skor fuzzy).

**Fix regex `is_model_status_query()` (bug sampingan):** commit `d80ec9d`. Ditemukan saat investigasi Grup D — brand name **"Academy Next Top Model" diakhiri kata "Model"**, jadi regex fallback `\bmodel\s+([a-z0-9]+)` di `is_model_status_query()` salah-tembak SETIAP kalimat yang menyebut nama akademi diikuti predikat apa pun (mis. "Academy Next Top Model **adalah** lembaga pelatihan" dianggap name-lookup untuk model bernama "adalah"). Terbukti sistemik, bukan cuma 2 skenario awal. Fix: negative lookbehind `(?<!top )` — mengecualikan match yang didahului "top " (satu-satunya posisi ini muncul di brand name), name-lookup genuine ("status model Sabrina") tidak terpengaruh.

**Grup D — Multi-intent:** commit `3bc0855`. Root cause: `about_academy` dan `homepage_info` HILANG dari `ordered_checks` (dipakai `detect_all_topic_intents()`) — detector individual masing-masing sudah benar (`is_about_academy_query()`/`is_homepage_info_query()`), tapi tidak pernah dicek saat multi-intent detection, jadi salah satu bagian pertanyaan gabungan hilang senyap. Sebelum fix ini, diinvestigasi dulu: apakah `is_about_academy_query()` dan `is_homepage_info_query()` bisa overlap? **Ya, tapi hanya untuk kalimat majemuk yang memang menyebut kedua topik** (bukan false-positive), dan konten hasilnya TIDAK redundan (dibuktikan preview `orchestrate_multi_intent_response()`). Fix: tambah 2 entry ke `ordered_checks` + 2 cabang ke `_answer_for_intent()`. `response_orchestrator.py` TIDAK perlu diubah (priority/label sudah ada sejak Tahap 4). Diverifikasi juga kombinasi 3-intent baru (belum pernah diuji sebelumnya) — bekerja benar.

### Bagian 1 (sesi ini, sebelum dokumen ini ditulis) — cek stale process
User melaporkan (via screenshot UI "Mindel") jawaban yang tampak masih salah setelah semua fix di atas. Dicurigai proses Flask lama (tanpa auto-reload) masih menjalankan kode versi lama di memori.
- **Hasil**: proses `python.exe` di port 5000 (PID 28160) ternyata **sudah** start SETELAH commit terakhir (`3bc0855`). Diuji LANGSUNG lewat HTTP nyata ke proses yang sedang berjalan (bukan test internal) untuk 4 query kunci — **semua sudah benar**.
- **Kesimpulan: bukan bug baru.** Proses yang sedang jalan sudah fresh. Kalau user masih melihat hasil lama di UI, kemungkinan itu snapshot/cache dari SEBELUM proses terakhir di-restart (~16:58 waktu commit terakhir sesi ini) — bukan masalah kode.

### Bagian 2 (sesi ini) — hipotesis "layer cache terpisah dari Flask" → root cause sebenarnya: variant starvation di `select_best_variant()`
User melaporkan lagi (via UI "Mindel" sungguhan, bukan curl) 4 query yang tampak menampilkan jawaban lama/generik meski sudah diverifikasi benar di Bagian 1. Hipotesis awal: ada layer cache TERPISAH dari Flask (Laravel `Cache::`, tabel DB, `localStorage`/`sessionStorage`, atau Service Worker) yang menyajikan jawaban basi.

**Audit cache — semua NEGATIF, tidak ditemukan cache apa pun:**
- `ChatbotController::chat()` (Laravel) — tidak ada `Cache::`/lookup DB untuk pasangan pertanyaan→jawaban; setiap request SELALU `Http::post()` fresh ke Flask. Satu-satunya fallback yang bypass Flask (`offlineFaqReply()`, baca `data/faq.json`) menghasilkan `source: laravel_offline`/`laravel_faq`, BUKAN `static_dictionary` — jadi kemunculan `source: static_dictionary` di UI justru bukti response genuinely dari Flask.
- `chat_logs` (SQLite) — write-only untuk analytics admin, tidak pernah dibaca balik untuk menjawab chat live.
- `resources/views/chatbot/widget_fixed.blade.php` (JS aktif, di-`@include` dari `welcome.blade.php`) — tidak ada `localStorage`/`sessionStorage`/variabel JS penyimpan riwayat Q&A; `fetch()` POST selalu fresh tiap submit.
- Service Worker — tidak terdaftar sama sekali di seluruh project (`grep serviceWorker` nihil).
- Ditemukan environment gotcha (dicatat, tidak berkontribusi ke bug ini): Apache/XAMPP port 80 TIDAK melayani project ini (`DocumentRoot` default `C:/xampp/htdocs`, redirect ke `/dashboard/`) — app sungguhan hanya jalan via `php artisan serve` di port 8000.

**Pembuktian lewat logging sementara** (`file_put_contents` 1 baris di awal & sebelum `return` sukses `ChatbotController::chat()`, ke `storage/logs/debug_chat_realtime.log` — **masih ada di kode saat ini, BELUM dihapus**, lihat catatan penutup) — mengonfirmasi: request sampai ke Laravel, Laravel terima balasan Flask yang identik dengan apa yang di-relay ke browser, dan Network tab browser (raw JSON, bukan hasil render) menunjukkan teks itu SAMA dengan yang di-log. Rantai server→browser terbukti bersih.

**Root cause sebenarnya**: `select_best_variant()` (`modules/knowledge_retriever.py:145-167`) memilih varian jawaban dari pool `responses.<intent>` di `academy_enhanced.json` berdasarkan skor kemiripan ke query. Untuk query generik (mis. "apa itu X", "jadwal kelas kapan"), beberapa varian pool bisa **skor identik (tie eksak)** karena kata pembeda antar varian tidak muncul di query — hanya kata yang sama di semua varian ("academy next top model") yang menyumbang skor. Tie-break lama: `top.sort(key=len)` lalu ambil `top[0]` — **selalu pilih varian TERPENDEK secara karakter**, deterministik. Akibatnya varian lain di pool **starvation permanen**, tidak pernah terpilih untuk query sejenis itu — user selalu melihat "jawaban yang sama" dan mengiranya cache/stale, padahal itu Flask yang genuinely SELALU balas varian yang sama karena tie-break-nya deterministik terhadap panjang string, bukan relevansi.

**4 field yang terbukti kena** (diuji dengan `rank_variants()` sungguhan, bukan simulasi manual):
| Field | Pool size | Contoh query tie |
|---|---|---|
| `about_academy` | 3 | "apa itu academy next top model" (3-way tie eksak) |
| `registration_requirements` | 2 | "apa syarat pendaftaran" (2-way tie eksak) |
| `homepage_info` | 5 | "siapa owner academy" (3-way tie di skor tertinggi) |
| `schedule_info` | 3 | "jadwal kelas kapan" (2-way tie di skor tertinggi) |

Field lain yang general/multi-varian (`programs_info`, `registration_steps`, `contact_admin`, `location_info`) diuji dengan query representatif — **tidak tie**, pemenang jelas berbeda skor, aman.

**Fix — commit `cab631a`**: `select_best_variant()` diubah HANYA di jalur tie (`len(top) > 1`) — `top.sort(key=len)` + ambil `top[0]` diganti `random.choice(top)`. Jalur normal (1 pemenang skor jelas) sama sekali tidak tersentuh. Parameter `prefer_shortest_on_tie` dipertahankan namanya (tidak di-rename) untuk minimalkan diff; tidak ada caller yang memanggilnya secara eksplisit (`app.py:444`, `app.py:2407`, `test_knowledge_retrieval.py:121` semua pakai default). Diverifikasi: 20x run untuk 2 query `about_academy` dan 10x run untuk masing-masing 3 field lain — semua varian yang tadinya starvation sekarang muncul dengan distribusi wajar; varian yang memang kalah skor (bukan bagian tie) tetap 0x, sesuai harapan.

**Efek samping ke regression suite** (lihat §4 untuk detail) — konten yang sekarang genuinely random per-run untuk 4 field ini butuh mode perbandingan baru (`--tolerate-variant-tie`) supaya tidak jadi false-positive "BERUBAH", tanpa menutupi bug asli (diverifikasi negatif: reply yang disabotase 1 karakter tetap terdeteksi BERUBAH).

Logging sementara yang dipasang untuk pembuktian di atas sudah dibersihkan (commit `30b5739`) setelah root cause terbukti dan diperbaiki — lihat §5 item 11.

### Bagian 3 (sesi ini) — stale process TERULANG (kedua kalinya) + fix permanen: Flask auto-reload
Setelah fix Bagian 2 (`cab631a`) di-commit, user test manual 8x berturut-turut lewat UI dan SELALU dapat variant yang sama persis — padahal seharusnya random. Peluang itu terjadi genuinely random (~0.015%) sangat kecil, jadi dicurigai fix belum aktif di proses yang melayani trafik.

- **Hasil**: PERSIS pola Bagian 1 terulang, tapi kali ini BENAR TERJADI. Proses Flask yang sedang jalan (PID 9588) start jam `17:52:43` — **~47 menit SEBELUM** commit `cab631a` (`18:39:25`). Flask dev server (`app.run(debug=False)`, tanpa reloader) meng-import modul sekali saat start dan tidak pernah baca ulang file yang berubah di disk sesudahnya.
- **Bukti**: 10x HTTP langsung ke proses lama (PID 9588) untuk "Ceritakan tentang Academy Next Top Model" → **10/10 identik** (varian terpendek, perilaku PRA-fix). Setelah proses di-restart (PID baru `28764`, start setelah `cab631a`) → 10x run baru → **3 varian semua muncul** (2x/5x/3x), dan 3x lewat jalur browser→Laravel→Flask juga bervariasi. Fix terbukti benar; masalahnya murni proses basi, bukan bug di kode maupun di Laravel/gunicorn/multi-worker (dikonfirmasi cuma 1 proses `python.exe`, Flask dev server polos tanpa gunicorn).
- **Fix permanen — commit `32e5c55`**: `app.run(host="0.0.0.0", port=5000, debug=False, use_reloader=True)` — host/port TIDAK berubah. `debug` tetap `False` (debugger interaktif Werkzeug tidak diaktifkan, cuma auto-restart saat file berubah). Diverifikasi: edit trivial (tambah 1 baris komentar kosong) memicu log `Restarting with watchdog (windowsapi)` — Werkzeug otomatis pakai reloader watchdog (package `watchdog` sudah terpasang di environment ini), BUKAN `Restarting with stat` seperti reloader fallback default; keduanya sama-sama valid, watchdog lebih efisien. Revert edit trivial juga memicu restart sekali lagi (dikonfirmasi log).
- **Efek samping yang perlu diketahui**: dengan reloader aktif, akan selalu ada **2 proses `python.exe`** saat Flask jalan (1 proses watcher/monitor + 1 proses worker yang benar-benar bind ke port 5000) — ini NORMAL, bukan tanda ada 2 server konflik. Kalau mengecek "berapa proses python yang jalan" di masa depan, jangan kaget lihat 2.
- **Dampak ke depan**: sejak fix ini, edit ke `app.py`/`modules/*.py`/apa pun yang di-import Flask akan otomatis ter-reload dalam beberapa detik — restart manual biasanya TIDAK perlu lagi. Kalau reloader gagal mendeteksi perubahan tertentu (jarang, tapi bisa terjadi untuk file yang di luar working directory watch-nya Werkzeug), restart manual seperti biasa tetap jadi fallback.
- **CAVEAT PENTING ditemukan sesi ini (Bagian 4)**: `use_reloader=True` HANYA memantau file `.py` yang ter-import (perilaku default Werkzeug, baik varian `stat` maupun `watchdog`). `data/academy_enhanced.json` (dan file data lain) **dimuat SEKALI** ke `ACADEMY_DATA` saat Flask start (`app.py`, module-level `json.load`) dan **TIDAK** ikut dipantau reloader — edit ke file JSON **tidak** otomatis memicu restart. Restart manual TETAP WAJIB setelah mengedit `academy_enhanced.json`/`faq.json`/dll.

---

## Bagian 4 (sesi ini) — update konten: 4 field disesuaikan dengan spec asli project

Izin eksplisit user untuk mengubah ISI TEKS (bukan logic/routing) di `data/academy_enhanced.json`, untuk 4 kelompok field. Commit terpisah per kelompok:

1. **`about_academy`** (commit `ae04be8`) — tambah 1 variant ke-4 di pool (sekarang 4 variant), sesuai teks spec. 3 variant lama tidak disentuh.
2. **`registration_steps`** (commit `8c3eec4`) — tambah 2 variant baru (konfirmasi ya/tidak "bisa online", dan jawaban "langkah selanjutnya setelah daftar"), plus 2 `knowledge_fields` baru (`online_confirmation`, `next_step`) dengan `strict_keywords` + `variant_filter_keywords` mengisolasi masing-masing ke variant barunya sendiri — pola PERSIS Grup C. Field lama (`register_page`, `full`) juga diberi `variant_filter_keywords` supaya tetap terkunci ke 3 variant list lama saja, tidak kebocoran ke 2 variant baru.
3. **`become_model_info`** (commit `fa018e5`) — tambah 2 variant prosa (bukan list bernomor) untuk pertanyaan umum "gimana cara jadi model". Variant list lama TIDAK dihapus; `variant_filter_keywords` field `full` diperluas supaya ketiganya (1 list + 2 prosa) jadi kandidat bersama.
4. **`homepage_info` + `benefits_joining`** (commit `dcaf3ad`) — tambah 1 variant baru masing-masing (versi owner tanpa embel-embel prestasi; versi manfaat dengan "kepercayaan diri"). Tidak ada `knowledge_fields` entry yang perlu diubah untuk keduanya (sudah general/pool-wide dari awal).

**Verifikasi live** (lewat `/chat` langsung ke Flask, 5-8x per query, plus 5-6x lewat jalur browser→Laravel:8000→Flask:5000 asli untuk query multi-intent):
- Semua variant baru terbukti bisa muncul; semua variant lama terbukti masih bisa muncul (tidak ada yang mati/hilang).
- `registration_steps`: "apakah pendaftaran bisa online" dan "setelah daftar langkah selanjutnya apa" **100% deterministik** ke variant barunya masing-masing (6/6 run) — isolasi field bekerja sempurna, bukan tie.
- **Temuan sampingan (bukan regresi, pre-existing)**: query "cara buat akun"/"halaman register"/"isi formulir" TERNYATA tidak pernah sampai ke field `register_page` lewat `/chat` — dicegat lebih dulu oleh layer `technical_support`/NB classifier (perilaku ini sudah ada SEBELUM sesi ini, tidak terkait perubahan konten). Isolasi `register_page` sendiri dikonfirmasi BENAR lewat pemanggilan `select_knowledge_answer()` langsung (bypass layer di atasnya) — hasilnya tetap 3 variant list lama, tidak bocor ke variant baru.
- `become_model_info`: untuk query yang literally mengandung kata "profesional" (mis. "gimana caranya jadi model profesional"), 2 variant prosa baru **menang skor secara deterministik** (bukan tie) atas variant list lama — legitimate karena kata "profesional" muncul persis di variant baru. Untuk query lebih pendek tanpa "profesional" (mis. "cara jadi model"), ketiganya baru benar-benar tie dan random.
- `homepage_info`: untuk pola "siapa owner...", variant baru (tanpa prestasi) **menang skor deterministik** (bukan tie) karena lebih match secara literal — sesuai maksud user untuk jalur multi-intent owner+manfaat.

**Regression suite**: 3x run `--ignore-wrapper --tolerate-variant-tie` terhadap `regression_baseline_post_variant_tie_fix.json` → **94/94 SAMA, 0 BERUBAH**, konsisten.

**Item backlog baru** (lihat §5) — `become_model_info` field `full` sekarang punya campuran format (1 list bernomor panjang + 2 prosa pendek) sebagai kandidat bersama; diterima apa adanya per keputusan user, dicatat untuk evaluasi ulang kalau UX terasa tidak konsisten nanti.

---

## Bagian 5 (sesi ini) — Bug fix konten + tes spec sisa + backlog cleanup

Prompt gabungan 3 bagian: Bagian A (bug nyata terkonfirmasi screenshot user), Bagian B (tes kategori spec 5-18 yang belum divalidasi), Bagian C (backlog cleanup). Pola kerja: root cause dulu → regression suite tiap perubahan → commit terpisah per item.

### Bagian A — bug nyata

**A1 — "nazwa" (dan nama pendek lain) salah routing — FIXED, commit `5f5cb14`.**
Root cause: `is_model_status_query()` (`app.py`) HANYA match kalau pesan mengandung kata "model"/"status"/"bernama"/dst, atau pola literal `model <nama>`. Query bare 1-2 kata tanpa kata kunci apa pun (mis. "nazwa") tidak match apa pun → jatuh ke NB classifier (confidence ~0.13) → clarification generik. Dikonfirmasi SISTEMIK: 6 nama model asli dari DB (Nazwa, Camilla, Kyna, Sabrina, Rara, Nathania) semua gagal identik, bukan spesifik ke "nazwa".
Fix: fungsi baru `is_bare_model_name_query()` — cek pesan ≤2 token terhadap daftar nama model **live dari DB** (bukan daftar statis/tebakan), match hanya kalau PERSIS (nama lengkap atau salah satu token nama) sama dengan model yang **sedang ada** saat ini. Reply eksplisit menyebut nama yang match ("Sepertinya Anda mencari model bernama X...") supaya kalau kebetulan salah tembak (kata umum yang kebetulan sama dengan nama model), langsung kelihatan jelas, bukan otoritatif diam-diam. Confidence dibatasi 0.85 (di bawah 0.95 untuk query eksplisit "status model X"). Diverifikasi: 0 false-positive untuk "halo"/"terima kasih"/"apa kabar"/"ok"/"oke"/"info"; query eksplisit "status model X"/"cari model X" tidak terpengaruh (tetap lewat jalur lama).

**A2 — lokasi TSM Cibubur generik — TIDAK ADA BUG, tidak ada perubahan.**
Data "GF Floor Second Atrium" SUDAH ada di kedua variant `location_info`, alias Exact QA `"apakah lokasinya di mall tsm cibubur"` sudah match persis. Diuji 9x (5x repeat + 4 variasi frasa) — semua konsisten benar dan lengkap. Kemungkinan besar screenshot user diambil saat window stale-process (lihat Bagian 1-3). Observasi kecil (bukan bug, tidak diubah): jawabannya statement, bukan konfirmasi "Ya, ..." untuk framing pertanyaan ya/tidak.

**A3 — biaya/pembayaran kurang variasi — FIXED, commit `a3926ca`.**
Root cause: 6 alias query berbeda (biaya, diskon, pembayaran, cicilan, fee model, biaya kontrak) semua map ke intent `pricing_sensitive` yang cuma punya 2 variant nyaris identik — bukan bug percabangan, memang cuma 1 pool kecil dipakai untuk semua sub-topik. Desain redirect-ke-admin (tidak expose harga) TIDAK diubah. Fix: tambah 3 variant "id" + 2 variant "en" baru, tetap redirect ke admin/WhatsApp, tidak ada angka harga di-disclose. Diverifikasi: variasi jawaban antar sub-topik sekarang nyata (5 variant berbeda muncul untuk 5 pertanyaan berbeda).

**A4 — benefit/manfaat/kelebihan "2 dari 3 sama" — TIDAK ADA BUG, tidak ada perubahan.**
Diuji 10x untuk masing-masing 3 query. Semua 100% DETERMINISTIK (bukan tie/random) dengan skor `score_query_similarity()` yang jelas beda (bukan starvation within-variant seperti bug lama): "benefit dari ikut akademi ini apa ya" menang tipis tapi jelas (0.178 vs 0.176) ke Variant 1; "apa manfaat ikut Academy Next Top Model?" menang jelas (0.47) ke Variant 1 juga (makanya 2 dari 3 kebetulan sama); "Kelebihan academy ini apa?" menang jelas (0.63) ke Variant 3 (baru, dari Bagian 4) karena frasa "academy ini" lebih match. Variant 2 tetap bisa menang untuk frasa lain ("keuntungan"/"akses"/"network"). Relevansi skor yang wajar, bukan bug.

**A5 — pertanyaan ambigu, opsi terlalu sempit — STOP saat itu, izin diberikan & DITERAPKAN kemudian (lihat Bagian 7, commit `0cceb6c`).**
Root cause dilacak sampai `rank_clarification_candidates()`/`_score_candidate()`/`candidate_gap` filtering (`modules/nlu_engine.py:647-694`) — bagian dari LOGIC Clarification Engine yang dilindungi guardrail. `memory.current_topic` genuinely `None` untuk sesi baru (bukan default "pendaftaran" seperti dikira — itu method lain, `resolve_reference()`), jadi grup topik yang dipakai SUDAH benar (`'default'`, 4 topik luas). Tapi jumlah opsi yang lolos filter gap (0.05) bervariasi 1-3 tergantung sebaran skor tiap query (query tanpa sinyal kata kunci apa pun cuma loloskan 1 opsi). Perbaikan genuine (mis. `_ensure_clarification_candidates()` trigger di `len(ranked) < N` bukan cuma `not ranked`, atau longgarkan `candidate_gap`) = mengubah ALGORITMA, bukan teks. `CLARIFICATION_INTROS` (bagian teks murni) sudah cukup variatif, tidak menyelesaikan keluhan inti kalau diubah sendirian. **Tidak diubah, menunggu izin eksplisit.**

### Bagian B — tes kategori spec 5-18 (belum pernah divalidasi)

**Catatan metodologi**: tidak ada file dokumen spec di repo — perbandingan dilakukan terhadap kebenaran faktual `academy_enhanced.json`/DB dan konsistensi perilaku, BUKAN pembanding kata-per-kata ke teks spec asli (tidak tersedia dalam konteks sesi ini).

- **Kategori 5-6 (jadwal, lokasi di luar TSM Cibubur)**: OK — semua faktual benar (Sabtu 11.00-15.00, Trans Studio Mall Cibubur GF Floor Second Atrium).
- **Kategori 7 (biaya/sensitif, di luar 5 yang di A3)**: **Temuan baru** — ada layer TERPISAH (`is_sensitive_query()`, "Layer 2 keyword detection", `app.py:3361` & duplikat di beberapa tempat lain, mis. `app.py:3535`/`4166`) dengan **1 STRING HARDCODED TUNGGAL** (bukan pool sama sekali, beda dari `pricing_sensitive` yang sudah diperbaiki A3) — dipakai untuk query biaya yang lebih umum, tidak match alias spesifik. Belum diperbaiki, butuh keputusan konten terpisah.
- **Kategori 9-12 (model DB — count/list/status/recommendation)**: sebagian besar OK (count/list/status/cek-nama semua benar terhadap data live). **2 temuan baru**:
  1. Pola "X ada berapa?" (kata "berapa" di AKHIR kalimat, bukan langsung sebelum kata "model") tidak match regex `is_model_count_query()` (`\bberapa\s+model\b`) — jatuh ke NB fallback generik. Contoh: "Model kategori kids ada berapa?", "Model remaja yang aktif ada berapa?". Perbaikan berisiko reintroduce BUG-6 (over-broad "berapa") kalau tidak hati-hati — butuh investigasi khusus seperti BUG-6 dulu.
  2. "Model apa saja yang belum tersedia?" — filter TERBALIK: minta yang TIDAK tersedia, hasil malah tampilkan yang TERSEDIA. Frasa "tidak tersedia"/"unavailable" sudah benar (BUG-3 lama), tapi "belum tersedia" (sinonim natural) tidak dikenali sebagai filter unavailable — gap keyword di `extract_model_filters()`.
- **Kategori 14 (multi-intent tambahan)**: **Temuan baru signifikan, 2 jenis**:
  1. "Jadwal kelas kapan dan di mana lokasinya?" dan "Apa syarat pendaftaran dan berapa biayanya?" — `detect_all_topic_intents()` **BENAR** mendeteksi kedua intent (dikonfirmasi lewat pemanggilan langsung), tapi jawaban final HANYA tampilkan 1 dari 2 bagian. Bug ada di komposisi/sintesis jawaban (`response_orchestrator.py` / `handle_multi_intent()`), **BUKAN di deteksi**. `response_orchestrator.py` logic-nya dilindungi guardrail ketat — TIDAK disentuh.
  2. "Program apa saja yang ada dan siapa ownernya?" dan "Bagaimana cara daftar dan apa saja programnya?" — di sini `detect_all_topic_intents()` SENDIRI cuma temukan 1 intent (bukan 2), karena `is_homepage_info_query()`/`is_program_query()` gagal match di dalam kalimat gabungan. Ini gap di level detector (app.py), pola serupa Grup D tapi kombinasi intent yang berbeda dari yang sudah diperbaiki.
- **Kategori 15-16 (bahasa natural, ambigu di luar 3 di A5)**: sebagian OK ("Mau tanya dong soal academy ini"/"Bantuin dong" → greeting + arahan wajar). **Temuan baru**: "Gmn caranya join?"/"Boleh minta info ga?"/pertanyaan random lain (bahkan "1+1 berapa?") sering diklasifikasi NB ke kelas `registration_info` dengan confidence TINGGI (0.6-0.97) TAPI **tidak ada handler konten untuk kelas ini** — selalu fallback "informasi belum tersedia, hubungi admin", kontradiktif dengan confidence tinggi yang ditampilkan. Ini menyentuh klasifikasi NB (dilindungi) — dilaporkan saja, tidak disentuh.
- **Kategori 17-18 (luar konteks, edge case)**: OK — "siapa presiden Indonesia"/"cuaca hari ini" → out-of-scope yang benar; gibberish → clarification (wajar).

### Bagian C — backlog cleanup

- **C1 — FIXED, commit `f320d10`.** 5 entry `REFERENCE_MAP` lain (`di sana`, `disana`, `yang tadi`, `yang tersebut`, `tadi`) diberi guard yang sama seperti "itu": skip substitusi kalau `current_topic` masih `None`. Set baru `_TOPIC_DEPENDENT_PRONOUNS`. Cek idiom "apa itu X" TETAP eksklusif untuk "itu" saja (tidak ada idiom setara untuk pronoun lain). Diverifikasi langsung via `ConversationMemory.resolve_reference()`: kelima pronoun sekarang tidak disubstitusi saat topic None, tapi tetap substitusi benar saat topic sudah ada.
- **C2 — FIXED, commit `1901d85`.** Entry dead-code `"info itu"` dihapus dari `REFERENCE_MAP`. Dikonfirmasi tidak ada perubahan perilaku (entry "itu" selalu duluan konsumsi substring "itu" di dalamnya).
- **C3 — DIDOKUMENTASIKAN, tidak ada perubahan kode.** Tidak ada `.env.example` di project. `.env` (root maupun `chatbot_hybrid/.env`) sudah di-gitignore, tidak pernah ter-track — sesuai instruksi, **TIDAK disentuh sama sekali** (bahkan untuk komentar). `GEMINI_API_KEY` di `chatbot_hybrid/.env` masih berisi placeholder (`isi_api_key_gemini_kamu`), bukan key asli. Status dead-config tetap seperti di §5 item 7 — perlu keputusan user (implementasi fallback beneran atau hapus).
- **C4 — FIXED, commit `bc88ce8` (lihat Bagian 6).** Rencana konsolidasi disetujui dan diterapkan.
- **C5 — FIXED, commit `9d2714b`.** 2 gap keyword: (1) `schedule_info.location_only` ditambah keyword varian "dimana" satu-kata (`jadwal kelas dimana`, `kelas dimana`, `dimana jadwal`, `dimana kelas`) — sebelumnya cuma cover "di mana" dua kata. (2) `contact_admin.address_social` specificity dinaikkan 1.3→1.6 (bukan hapus keyword "admin" dari field `whatsapp`, supaya tidak merusak query existing seperti "saya ingin tanya admin langsung" yang cuma match via kata "admin"). Diverifikasi langsung via `select_knowledge_answer()`: instagram/ig/follow query sekarang benar ke variant alamat, hubungi/kontak/nomor tetap benar ke variant WhatsApp.

### Regression suite kumulatif Bagian A + C
Baseline baru `regression_baseline_post_bagianA_bagianC_fix.json` (commit `2643437`) — self-consistent 3x run → **94/94 SAMA**. Dibanding baseline SEBELUMNYA (`regression_baseline_post_variant_tie_fix.json`): **93 SAMA, 1 BERUBAH** — 1 itu adalah drift A3 yang sudah diketahui dan sah (`berapa byaya pendaftaran` pilih variant `pricing_sensitive` berbeda karena pool diperluas). **0 regresi tak terduga.**

---

## Bagian 6 (sesi ini) — C4 diterapkan, 2 bug kategori 9-12 (Bagian 5B) diperbaiki, item #18 (Opsi 2) diterapkan sebagian

**C4 — konsolidasi `openai_client` (commit `bc88ce8`)**: 3 blok jadi 1, posisi setelah `load_dotenv()`, validasi `.startswith("sk-")` dipertahankan (sebelumnya hilang di blok terakhir). Diverifikasi LANGSUNG (bukan lewat print "DEBUG:" yang ternyata di-suppress oleh fitur noise-control `CHATBOT_DEBUG` yang sudah ada sejak sebelum sesi ini) via akses `openai_client` langsung: key asli (placeholder, bukan awalan "sk-") → `None` (benar); key palsu ber-awalan "sk-" (simulasi via env override) → instance `OpenAI` asli terbentuk (benar). Regresi 94/94 SAMA.

**2 bug Bagian 5B kategori 9-12 (app.py, bukan guardrail) — keduanya FIXED:**
- **commit `909c88e`**: `"belum tersedia"` ditambahkan ke daftar keyword `unavailable_only` di `extract_model_filters()` — sebelumnya jatuh ke `elif` (`available_only`) karena mengandung substring "tersedia", membalik filter jadi terbalik total.
- **commit `758d253`**: `is_model_count_query()` ditambah pola `\bada\s+berapa\b` (terpisah dari `\bberapa\s+model\b` yang sudah ada) untuk menangkap "X ada berapa?" (kata "berapa" di akhir). Dibuktikan TIDAK reintroduce BUG-6: `"usia berapa saja model yang terdaftar"` tidak mengandung "ada berapa" (tidak ada kata "ada"), tetap tidak ter-match.

**Item #18 — Opsi 2 diterapkan (2 commit terpisah), hasil CAMPURAN:**
- **`registration_requirements.payment`** (commit `e8d0e2d`): `"biaya syarat"` → `"biaya sebagai syarat"`. **FIXED PENUH** — "Apa syarat pendaftaran dan berapa biayanya?" sekarang tampilkan KEDUA bagian, termasuk lewat `resolved_message`.
- **`schedule_info.location_only`** (commit `77a2b2a`): hapus `"di mana jadwal"` tanpa pengganti (dibuktikan matematis tidak ada keyword pengganti yang adil memisahkan genuine vs gabungan — lihat detail di riwayat percakapan). **FIXED SEBAGIAN** — "jadwalnya di mana ya" tetap dapat jawaban lengkap dan benar (via `schedule_info` bukan lagi redirect `location_info`, info lokasi tetap ada di teksnya). TAPI "Jadwal kelas kapan dan di mana lokasinya?" **MASIH cuma tampilkan 1 bagian** (lokasi saja, jadwal hilang) — root cause BARU ditemukan: keyword `"lokasi kelas"` (dipertahankan, terbukti aman terhadap query mentah) TERNYATA juga rentan terhadap teks HASIL reference resolution ("lokasinya"→"lokasi academy" menambahkan token "lokasi" yang tadinya tidak ada). Item terbuka baru — lihat §5.

**Insiden infrastruktur (bukan bug kode)**: di tengah verifikasi item #18, service MySQL (`MySQL80`, Windows service) sempat mati/disabled, menyebabkan regression suite palsu menunjukkan 84/94 "BERUBAH" (semua query terkait model/DB gagal karena DB unreachable, bukan karena perubahan kode). User mengaktifkan ulang MySQL (lewat XAMPP, port 3306 listening dengan proses berbeda dari service `MySQL80` — kemungkinan dua instalasi MySQL terpisah di mesin ini). Setelah DB pulih, regression suite dijalankan ulang dan bersih (94/94 SAMA terhadap perubahan yang valid). **Pelajaran untuk sesi berikutnya**: kalau regression suite tiba-tiba menunjukkan BANYAK BERUBAH sekaligus (bukan 1-2), curigai dulu infrastruktur (DB/API down) sebelum menyimpulkan itu regresi kode — cek log untuk `[DB REALTIME NOTICE]`/`[DB API ERROR]` connection-refused/timeout.

---

## Bagian 7 (sesi ini) — A5 diterapkan permanen; item #18 lanjutan ditutup sebagai known limitation

**A5 — FIXED, commit `0cceb6c`.** Izin final diberikan untuk menerapkan permanen perubahan yang sebelumnya cuma didemokan lalu di-revert (Bagian 5). `_ensure_clarification_candidates()` (`modules/nlu_engine.py`) diubah dari `if ranked: return ranked` jadi `if len(ranked) >= CLARIFICATION_POLICY['max_candidates']: return ranked` — kalau hasil ranking kurang dari 3 kandidat, fallback ke `_default_clarification_candidates()` (3 topik luas). `candidate_gap` dan sisa algoritma scoring TIDAK disentuh (sesuai izin terbatas). Diverifikasi: 3 query ambigu ("Bisa bantu saya?", "Ada info?", "Saya bingung") menghasilkan teks IDENTIK dengan hasil dry-run sebelumnya (3 opsi luas: proses pendaftaran, lokasi, program). Regression suite 94/94 SAMA, 0 BERUBAH.

**Item #18 lanjutan ("lokasi kelas") — DITUTUP sebagai known limitation, BUKAN diperbaiki lebih lanjut di sesi ini.** Keputusan eksplisit user: jangan ditambal lagi dengan pola keyword-removal yang sama (sudah terbukti whack-a-mole — tambal 1 keyword, keyword lain di field yang sama muncul sebagai instance baru). Solusi struktural (Opsi 1: perbaiki `_score_field()` supaya butuh kedekatan frasa; atau Opsi 3: per-intent answer pakai fragmen kalimat, bukan kalimat penuh) **dijadwalkan untuk sesi audit terpisah**, bukan sesi ini — butuh rencana matang setara BUG-5 (scan seluruh knowledge base untuk field `redirect_intent` lain yang berpotensi sama rentannya, sebelum menyentuh algoritma inti yang dipakai di mana-mana). Known limitation yang tersisa: kombinasi multi-intent "jadwal + lokasi" tertentu (mis. "Jadwal kelas kapan dan di mana lokasinya?") masih bisa cuma menampilkan 1 dari 2 bagian jawaban.

---

## Bagian 8 (sesi ini) — Admin Panel Laravel: security fix, Activity Report rebuild, cleanup CSS

**Beda scope dari Bagian 1-7:** bagian ini murni tentang **Admin Panel Laravel** (`routes/web.php`, `app/Http/Controllers/ChatbotController.php`, `resources/views/admin_*.blade.php`) — BUKAN logic NLU/retrieval Python yang dilindungi guardrail di §2. Tidak ada satu pun file Python yang tersentuh di seluruh Task 1-3 sesi ini (dikonfirmasi eksplisit tiap tahap via `git status` + regression suite 94/94 tetap 0 BERUBAH setiap kali).

**Konteks penting sebelum Task 1 dimulai:** hampir seluruh Admin Panel (routing chatbot, `ChatbotController`, `EnsureUserIsAdmin` middleware, semua view `admin_chatbot_*`/`admin_intents`/`admin_chat_logs`, OTP system, dan banyak fitur lain yang WIP seperti `ContractController`/`PaymentService`/`TwoFactorAuthService`/`CloudBackupService`) sudah ada di working tree tapi **belum pernah ter-commit sama sekali** — commit terakhir sebelum sesi ini (`9c024d0`) bahkan tidak punya satu baris pun route `/chatbot/*`. Sebelum bisa mengerjakan Task 1 (yang subjeknya adalah salah satu route di dalam kode belum-committed itu), seluruh working tree itu di-commit dulu sebagai baseline terpisah (`574c4a1`) supaya fix keamanannya bisa jadi commit tersendiri yang revertible tanpa ikut menghapus pekerjaan lain.

### Task 1 — Security: `/chatbot/train` tanpa middleware auth

**Root cause:** route `POST /chatbot/train` (dipanggil tombol "Sync & Retrain AI") ada di luar `Route::middleware(['auth','admin'])` group — siapa pun tanpa login bisa memicu job retraining.

**Fix — commit `beab450`** (terpisah dari baseline `574c4a1`): pindahkan route itu ke dalam grup `['auth','admin']` yang sama dengan endpoint admin chatbot lain. Diff HANYA 2 baris di `routes/web.php`.

**Verifikasi:**
- Tanpa login: `POST /chatbot/train` → 401 (JSON/AJAX) / 302 ke `/login` (browser) — sebelumnya diterima langsung.
- Admin login: diverifikasi via Laravel feature test (`actingAs` role admin) — lolos middleware sampai ke controller, tidak 401/403/302.
- Efek samping ditemukan & dilaporkan (bukan bug baru): `ChatbotController::train()` (sudah ter-commit sejak `30b5739`) memanggil `App\Jobs\ProcessChatbotTraining` yang sebelumnya TIDAK PERNAH ter-commit — akan crash "Class not found" di clone bersih. Ter-resolve otomatis begitu baseline `574c4a1` commit (file Job-nya memang sudah ada di disk, cuma belum masuk git).

### Task 2 — Chat Logs (mockup) dihapus, Activity Report dibangun ulang jadi fungsional

**Temuan kritis sebelum implementasi:** `ChatbotController::adminAnalytics()`/`buildAdminReportData()` mengecek 2 file SQLite kandidat, urutan lama mengecek `chatbot_hybrid/logs_db/chat_logs.db` LEBIH DULU — file ini ADA tapi tabel `chat_logs`-nya 0 baris (folder `logs_db/` terbukti orphan, tidak direferensikan modul Python manapun). Akibatnya dashboard utama DAN Activity Report **selalu menampilkan 0 percakapan**, padahal `chatbot_hybrid/chat_logs.db` (yang benar-benar ditulis `modules/chat_logger.py`) punya 987+ baris data asli.

**Fix — commit `519a7be`:**
- `resolveChatLogDbPath()`: urutan kandidat ditukar — `chatbot_hybrid/chat_logs.db` dicek duluan.
- `admin_chat_logs.blade.php` **DIHAPUS** — halaman ini 100% mockup statis (semua data hardcoded termasuk tanggal palsu di masa depan `2026-04-26`), TIDAK PERNAH terhubung ke `chat_logs.db` sama sekali. Route + link sidebar-nya ikut dihapus.
- `admin_chatbot_report.blade.php` (Activity Report) dirombak: 4 stat card yang duplikat dengan dashboard utama dihapus; ditambah filter FUNGSIONAL (tanggal, intent, keyword, status handoff) via GET query string; ditambah export CSV yang mewarisi filter aktif; ditambah modal "Lihat Detail" per baris (vanilla JS, dibangun pakai `textContent`/DOM API — bukan `innerHTML` — supaya tidak stored-XSS kalau ada pesan chat yang pernah berisi tag HTML).
- Sidebar label `cb_sidebar_intents`: "Intent Management" → "FAQ Management" (id/en), plus 3 teks hardcoded senada di `admin_intents.blade.php`.
- Dashboard: tombol Quick Action baru "Buka Activity Report" di samping tombol "Buka Laporan" (Evaluation Report) yang sudah ada.

**Verifikasi:** `total_conversations` 987 (dulu 0); filter by intent & by keyword diuji — tabel benar-benar menyempit sesuai kondisi (diverifikasi tiap baris hasil filter keyword genuinely mengandung keyword-nya, bukan cuma "tampilan berubah"); export CSV isi-nya diverifikasi ikut filter aktif (semua baris `intent=schedule_info` saat filter itu aktif); modal detail diverifikasi untuk 2 baris berbeda — `data-*` attribute per tombol dicocokkan langsung ke isi DB (id, session_id, user_message) untuk membuktikan tidak tertukar antar baris. Regression suite 94/94 SAMA.

### Task 3 — Audit tombol + tampilan, lalu perbaikan CSS terpilih

**Audit tombol (read-only):** semua tombol di 4 halaman admin yang tersisa (Dashboard, FAQ Management, Evaluation Report, Activity Report) **sudah bekerja** — tidak ada placeholder lagi setelah Chat Logs mockup dihapus di Task 2. Ditemukan 1 file mati: `admin_model_training.blade.php` (route `/admin/model-training` cuma `redirect()`, view ini tidak pernah dipanggil `view()` di mana pun).

**Audit tampilan (bug CSS nyata, dibuktikan lewat compiled CSS, bukan opini desain):** admin panel memuat Tailwind lewat bundle statis precompiled `tailwindcss@2.2.19` dari CDN jsdelivr (BUKAN Play CDN yang JIT-compile apa saja) — siapa pun yang menulis syntax Tailwind v3 (bracket arbitrary-value, `line-clamp-*`, varian `disabled:` yang tidak diaktifkan default di v2) dapat kode yang terlihat benar tapi diam-diam 0 efek, tanpa error/warning apa pun. Dikonfirmasi dengan download langsung file CSS terkompilasi dan grep literal tiap class yang dicurigai.

7 item ditemukan, **3 diperbaiki sesi ini (commit `df6cdd2`)**, 4 dicatat sebagai backlog (lihat §5):

1. `xl:grid-cols-[minmax(0,1fr)_430px]` (`admin_chatbot_management.blade.php`) — FIXED. Diganti class custom `.dashboard-hero-grid` (CSS ditambahkan ke `<style>` lokal file yang sama, pola sudah ada sebelumnya di file itu). Diverifikasi: render 1-kolom di bawah 1280px, 2-kolom (konten + 430px) di atas 1280px — dibuktikan via snapshot HTML halaman asli (lihat catatan verifikasi di bawah).
2. `max-h-[900px]` (file sama) — FIXED. Diganti `.max-h-900`.
7. `disabled:opacity-50` (4 tombol, 2 di dashboard + 2 di FAQ Management) — FIXED. Dihapus dari markup, diganti rule semantik `button:disabled { opacity:.5; cursor:not-allowed; }` di `<style>` lokal masing-masing file (supaya tidak mati lagi kalau ada yang rename class Tailwind-nya di masa depan). Diverifikasi: computed style sebelum/sesudah `disabled=true` untuk ke-4 tombol — opacity 1→0.5, cursor pointer→not-allowed.

**Catatan metodologi verifikasi visual:** karena login browser butuh mengetik password (walau cuma password sementara buatan sendiri untuk QA), itu diblokir classifier keamanan environment — sesuai desain, tidak dilanggar/di-workaround. Verifikasi visual dilakukan lewat snapshot HTML asli halaman ter-autentikasi (diambil via Laravel feature test `actingAs()`, BUKAN login form sungguhan) yang dibuka sebagai file statis di browser, plus inspeksi `getComputedStyle()` langsung — hasilnya identik dengan apa yang akan dilihat admin sungguhan karena HTML/CSS-nya sama persis, cuma data JS `fetch()` yang tidak aktif (tidak relevan untuk verifikasi CSS/layout).

**Housekeeping (commit `df6cdd2`, sama dengan fix CSS di atas):**
- `resources/views/admin_model_training.blade.php` dihapus (dead file, dikonfirmasi 0 referensi `view('admin_model_training')` di seluruh codebase sebelum dihapus). Route redirect-nya TETAP ada (tidak butuh view).
- `chatbot_hybrid/logs_db/` (folder + `chat_logs.db`, `chatbot_analytics.db`, `chatbot_feedback.db`) dihapus — dikonfirmasi ORPHAN sepenuhnya: tidak direferensikan modul Python manapun (`analytics_system.py`/`feedback_system.py` yang "harusnya" pakai nama file itu bahkan tidak di-import `app.py`), dan satu-satunya tabel berisi data (`session_summary`, 460 baris) terbukti cuma snapshot BASI dari sebelum tanggal file (11 April) — `chatbot_hybrid/chat_logs.db` yang aktif punya versi tabel yang sama dengan 918 baris (lebih lengkap), jadi tidak ada data unik yang hilang.

---

## Bagian 9 (sesi ini) — Item #21: audit sistemik `_score_field()` + fix Opsi 3 + Opsi 1

**Catatan penting:** audit lengkap item #21 awalnya cuma disampaikan sebagai laporan chat (tidak ditulis ke file ini saat itu). Bagian ini mengonsolidasikan audit tersebut PLUS hasil eksekusi fix, jadi satu-satunya sumber tercatat untuk seluruh item #21.

### Audit (read-only, sebelum eksekusi apa pun)

Scan MENYELURUH seluruh **41 field** (bukan 31 seperti perkiraan awal — `programs_info` sendiri punya 9 sub-field) di 10 intent yang punya `knowledge_fields` (`schedule_info`, `registration_requirements`, `registration_steps`, `become_model_info`, `contact_admin`, `programs_info`, `about_academy`, `location_info`, `photo_upload`, `homepage_info`), pakai `_score_field()`/`select_knowledge_answer()` ASLI (import langsung, bukan reimplementasi) terhadap `academy_enhanced.json` ASLI.

**8 field terbukti RENTAN (skor field mengalahkan skor general/full pada kalimat gabungan, padahal kalah sendirian):**
1. `schedule_info.location_only` → redirect `location_info` (known limitation lama, item #18)
2. `registration_requirements.payment` → redirect `pricing_sensitive` (2 dari 3 keyword-nya belum tertutup fix lama)
3. `become_model_info.requirements` → redirect `registration_requirements` (**baru ditemukan**)
4. `become_model_info.steps` → redirect `registration_steps` (**baru ditemukan**)
5. `become_model_info.programs` → redirect `programs_info` (**baru ditemukan**)
6. `become_model_info.schedule` → redirect `schedule_info` (**baru ditemukan**)
7. `become_model_info.photo` → redirect `photo_upload` (**baru ditemukan**)
8. `become_model_info.pricing` → redirect `pricing_sensitive` (**baru ditemukan**)

Plus 1 field kategori RENDAH (same-intent, salah sub-field bukan salah topik): `registration_requirements.photos` (keyword 1-kata "foto" ke-trigger kalimat gabungan dengan topik `photo_upload`).

**Klasifikasi:** SEMUA 8 field kategori TINGGI diklasifikasikan (b) — tidak bisa ditambal andal dengan keyword saja, karena kata kunci redirect-nya SELALU gabungan (kata generik topik `become_model_info` sendiri) + (kata generik topik target redirect) — narrowing keyword cuma menggeser masalah (whack-a-mole, sudah terbukti sebelumnya di item #18).

**3 opsi struktural dibandingkan** (Opsi 1: `_score_field()` sadar multi-intent via `detect_all_topic_intents()`; Opsi 2: per-fragmen routing sebelum scoring; Opsi 3: wajibkan kedekatan frasa untuk keyword ≥2 kata, hapus fallback token-scatter) — tanpa rekomendasi, murni perbandingan kompleksitas/risiko/effort.

### Eksekusi — Opsi 3 dipilih, commit `cdbfc9d`

**Fix:** `modules/knowledge_retriever.py:182` — untuk keyword ≥2 kata, HANYA match lewat exact-substring (`k in q`); fallback `all(t in q.split()...)` (tidak peduli urutan/jarak kata) dihapus KHUSUS untuk keyword ≥2 kata. Keyword 1-kata TIDAK berubah sama sekali (secara matematis kondisinya identik dengan sebelum fix untuk kasus itu).

**Verifikasi 41 field (tabel lengkap, bukan sampling):** SEMUA 41 field diuji dengan kalimat genuine masing-masing sebelum vs sesudah fix — **0 regresi**. Beberapa field skornya turun (keyword sekunder yang tadinya cocok lewat scatter kini tidak) tapi field itu tetap MENANG (skor >0 dan tetap di atas sibling-nya) — tidak ada perubahan jawaban aktual.

**Verifikasi 8 field rentan — HASIL CAMPURAN, PENTING:**

| Field | Status setelah fix |
|---|---|
| `schedule_info.location_only` | ✅ **TERTUTUP PENUH** — 4/4 varian kalimat yang tadinya hijack (termasuk varian "dimana" digabung 1 kata) sekarang field=0.000, general menang |
| `become_model_info.requirements` | ✅ **TERTUTUP** |
| `become_model_info.pricing` | ✅ **TERTUTUP** |
| `become_model_info.steps` | ❌ **MASIH HIJACK** — skor field TIDAK berubah sebelum/sesudah |
| `become_model_info.programs` | ❌ **MASIH HIJACK** |
| `become_model_info.schedule` | ❌ **MASIH HIJACK** |
| `become_model_info.photo` | ❌ **MASIH HIJACK** |
| `registration_requirements.payment` (2 keyword sisa) | ❌ **MASIH HIJACK — belum tertutup, berbeda dari asumsi awal** |

**Root cause kenapa 5 dari 8 TIDAK tertutup:** fix Opsi 3 cuma menghapus jalur "token tersebar TIDAK berdekatan". 5 kasus yang gagal ternyata exploit-nya BUKAN token tersebar — keyword redirect field-nya (mis. `"cara daftar"` di `become_model_info.steps`) muncul sebagai **frasa berdekatan LITERAL** di dalam klausa topik lain yang genuinely digabung user (mis. "...dan bagaimana **CARA DAFTAR** di academy" — "cara daftar" memang berdampingan, bukan tersebar). Kondisi `k in q` (substring, sengaja TIDAK disentuh karena wajib untuk query single-topic genuine) otomatis tetap match. Ini pola yang BERBEDA dari yang ditutup fix ini, meski akar masalahnya related (keyword redirect field terlalu generik/tumpang tindih dengan cara topik targetnya sendiri biasa ditanyakan).

`registration_requirements.photos` (kategori RENDAH) — juga **masih salah sub-jawaban** (keyword 1-kata, tidak tersentuh fix Opsi 3 by design).

**Regression suite:** 94/94 SAMA, 0 BERUBAH terhadap `regression_baseline_post_bagianA_bagianC_fix.json`.

**Status setelah Opsi 3 saja: SEBAGIAN SELESAI.** `location_only` (known limitation lama) TERTUTUP PENUH. 2 dari 6 field `become_model_info` baru TERTUTUP. `registration_requirements.payment` (celah lama lainnya) **MASIH TERBUKA** meski awalnya diasumsikan fix ini akan menutupnya sekaligus — asumsi itu terbukti salah. 5 kasus sisa butuh pendekatan tambahan.

### Opsi 1 — audit kelayakan + eksekusi, commit `5c4cf13`

**Audit kelayakan:** `modules/knowledge_retriever.py` dikonfirmasi 0 import dari `app.py` (cuma stdlib) — manggil balik `detect_all_topic_intents()` (didefinisikan di `app.py`) dari dalam modul ini akan circular import DAN salah arah arsitektur. Alternatif: teruskan flag `suppress_redirect_fields: bool` dari caller yang SUDAH tahu hasil deteksi topik, bukan modul scorer manggil balik ke atas.

**Temuan penting saat audit:** 5 fungsi `get_X_knowledge()` (`get_registration_requirements_knowledge`, `get_registration_steps_knowledge`, `get_photo_upload_knowledge`, `get_schedule_knowledge`, `get_become_model_knowledge`) ternyata dipanggil dari **DUA** tempat, bukan satu — `_answer_for_intent()` (jalur multi-intent, `app.py:2218`) DAN `retrieve_academy_topic_reply()` (jalur single-topic, `app.py:2067`, via referensi fungsi di list `topic_handlers` — luput dari grep literal pertama). Jadi flag suppression WAJIB eksplisit (default `False`), tidak bisa diasumsikan implisit dari "dipanggil lewat fungsi ini = pasti multi-intent".

**Simulasi sebelum eksekusi:** 6/6 kasus hijack sisa akan tertutup (general/full menang) kalau field `redirect_intent` dipaksa skor 0 saat flag aktif; 8/8 field redirect diuji ulang genuine query-nya sendiri dengan flag TIDAK aktif — skor identik 100% dengan sebelum perubahan (0 dampak ke jalur single-topic).

**Eksekusi:** tambah param `suppress_redirect_fields: bool = False` ke `select_knowledge_answer()` + `pick_academy_response()` (`knowledge_retriever.py`), diteruskan lewat `_pick_academy_response()` + 5 fungsi `get_X_knowledge()` (`app.py`) — SEMUA default `False`, 0 titik lama berubah perilaku. HANYA `_answer_for_intent()` (satu-satunya caller adalah `handle_multi_intent()`, sudah menjamin `len(intents) >= 2`) yang eksplisit set `suppress_redirect_fields=True` di 5 pemanggilannya.

**Verifikasi field-level (langsung, bukan simulasi):** SEMUA 8 kasus hijack dikonfirmasi tertutup via pemanggilan langsung `_answer_for_intent()` — tiap topik sekarang mengembalikan jawaban genuine miliknya sendiri, bukan lagi redirect ke topik lain.

**Verifikasi single-topic (lewat `/chat` ASLI, bukan pemanggilan internal):** ke-8 field redirect diuji ulang dengan query genuine masing-masing lewat HTTP `/chat` sungguhan — SEMUA 8 tetap redirect ke target aslinya seperti sebelum perubahan (mis. `"kelas dimana lokasinya"` tetap dijawab dengan lokasi, `"apa syarat jadi model"` tetap dijawab dengan syarat pendaftaran). 0 dampak dikonfirmasi di level HTTP nyata, bukan cuma fungsi internal.

**Regression suite:** 94/94 SAMA, 0 BERUBAH.

**TEMUAN BARU saat verifikasi end-to-end lewat `handle_multi_intent()` — jawaban GABUNGAN (bukan per-topik) untuk 3 dari 6 kasus `become_model_info` masih cuma tampilkan 1 topik:**

| Kombinasi | `_answer_for_intent` per-topik benar? | Jawaban gabungan FINAL tampilkan keduanya? |
|---|---|---|
| `become_model_info` + `schedule_info` | ✅ ya | ❌ cuma jadwal |
| `become_model_info` + `programs_info` | ✅ ya | ❌ cuma program |
| `become_model_info` + `photo_upload` | ✅ ya | ❌ cuma foto |
| `become_model_info` + `registration_steps` | — | N/A, gap detector lama (item #19), BUKAN regresi dari fix ini |
| `registration_requirements.payment` (2 varian) | ✅ ya | ✅ **YA, 2 section terpisah muncul** |

**Root cause temuan baru:** BUKAN hijack lagi (field-level scoring sudah benar, dikonfirmasi langsung) — `become_model_info`'s jawaban "full" (canned, sudah lama begitu, bukan hasil sesi ini) merangkum jadwal/program/foto sebagai poin bernomor di dalam teksnya sendiri. `response_orchestrator.py`'s deduplikasi (logic dilindungi guardrail sejak Tahap 1, TIDAK disentuh) mendeteksi overlap konten ini dan membuang salah satu section — akibatnya jawaban akhir cuma 1 topik meski keduanya sudah benar secara individual. Kasus `payment` tidak kena masalah ini karena kontennya tidak overlap signifikan dengan jawaban `pricing_info`.

**Dicatat sebagai item #26 baru** (lihat backlog) — audit lengkap + fix sudah selesai, lihat sub-bagian di bawah.

**Status akhir item #21: field-level scoring FULLY FIXED (8/8 kasus, dikonfirmasi field-level + single-topic via `/chat` asli + regression suite 94/94).** Item #21 (scope: `_score_field()`/`select_knowledge_answer()`) ditutup sebagai selesai.

### Item #26 — audit + fix, commit `a8f4a53`

**Root cause persis:** `response_orchestrator.py`'s `DEDUP_FINGERPRINT_KEYS` (6 kategori: `location`, `schedule`, `wa_admin`, `program`, `register`, `syarat`, masing-masing daftar frasa literal) + `_compute_fingerprints()` — kalau fingerprint section BARU overlap dengan fingerprint yang sudah "diklaim" section SEBELUMNYA (urut `INTENT_PRIORITY`, angka kecil duluan), section baru itu **dibuang seluruhnya** (bukan di-trim). `become_model_info`'s variant 0 (621 karakter, list bernomor, isi pool `responses.become_model_info`) literal menyentuh **6 dari 6 kategori sekaligus** (merangkum syarat+program+jadwal+lokasi+WA+register dalam satu teks) — karena prioritasnya (70) SELALU lebih rendah dari topik lain (30-65) yang dites, variant ini SELALU kalah dan dibuang. Dikonfirmasi dengan skor fingerprint nyata untuk 3 kasus (`schedule_info` vs `become_model_info`: overlap `{schedule, location}`; `programs_info`: overlap `{program}`; `photo_upload`: overlap `{wa_admin, syarat}`).

**Temuan kunci:** pool `become_model_info.full` (setelah filter `variant_filter_keywords`) punya 3 variant — variant 0 (6/6 fingerprint), variant 2 (1/6, cuma "program"), variant 3 (0/6). Variant 2 TIDAK cukup aman sendirian (dibuktikan: untuk query `programs_info`, variant 2 menang skor relevansi murni di atas variant 3 — `0.3976` vs `0.3872`, BUKAN tie — jadi kalau cuma exclude variant 0, variant 2 akan terpilih dan TETAP collide dengan section `programs_info`). Filter harus KETAT (cuma variant ber-fingerprint MINIMUM di pool yang lolos, bukan sekadar exclude 1 variant tertentu).

**Fix (`modules/knowledge_retriever.py`):** `resolve_field_answer()` terima param `suppress_redirect_fields` (flag yang sama dari item #21) — kalau True, `variants` disaring ke HANYA yang fingerprint-hit-count-nya SAMA DENGAN nilai minimum di pool (generik, bukan hardcode nama variant) sebelum `select_best_variant()` dipanggil. `select_best_variant()` sendiri (tie-break random dari fix Bagian 2) **TIDAK disentuh sama sekali** — cuma daftar kandidatnya dipersempit. Konstanta `DEDUP_FINGERPRINT_KEYS` diimpor READ-ONLY dari `response_orchestrator.py` (dikonfirmasi dulu 0 risiko circular import — file itu cuma import `random`/`re`/`typing.Optional`, sudah dicek exhaustive) — **TIDAK ADA baris kode di `response_orchestrator.py` yang diubah**.

**Verifikasi:**
- Ketiga kasus yang gagal (schedule/programs/photo) diuji ulang lewat `/chat` asli — SEMUA sekarang menampilkan KEDUA section, termasuk `programs_info` yang jadi concern spesifik (variant 3 yang terpilih, bukan variant 2 yang tadinya menang skor).
- Single-topic "gimana cara jadi model" diuji 8x lewat `/chat` asli — variant 0, 2, DAN 3 semuanya masih muncul acak (6x variant 2, 1x variant 0, 1x variant 3) — keragaman TIDAK hilang untuk jalur single-topic, karena `suppress_redirect_fields=False` di jalur itu.
- Regression suite 94/94 SAMA, 0 BERUBAH.

**Trade-off yang disadari & diterima (keputusan eksplisit user):** karena cuma ADA 1 variant 0-fingerprint di pool saat ini (variant 3), filter ketat ini membuat variant 3 jadi SATU-SATUNYA kandidat yang deterministik untuk KONTEKS MULTI-INTENT `become_model_info.full` secara spesifik — tidak ada tie-break random di situasi itu SAJA (single-topic tetap 100% random 3-arah seperti biasa). Kalau pool dapat variant baru ber-fingerprint 0 di masa depan, random otomatis aktif lagi tanpa perlu ubah kode.

**Catatan untuk masa depan:** kalau ada yang menambah variant baru ke `responses.become_model_info` (atau field/intent lain yang overlap dengan topik lain), cek dulu fingerprint-nya (`_fingerprint_hit_count()`, atau langsung `_compute_fingerprints()` dari `response_orchestrator.py`) supaya tidak collide lagi dengan topik lain di jalur multi-intent — pola yang sama bisa muncul untuk field/intent LAIN yang belum diaudit sejauh ini (item #26 cuma scope ke `become_model_info.full`, belum full-scan ke semua field seperti item #21).

---

## Bagian 10 — Admin Panel Audit (Chatbot Management & Training)
## Status: AUDIT SELESAI, FIX 1 & FIX 2 SELESAI DIKERJAKAN DAN DIVERIFIKASI

### Konteks
User menemukan 2 masalah di halaman admin `/admin/chatbot-management`:
1. "Run Evaluation" kadang gagal dengan pesan generik "exit code tidak berhasil"
2. "Sync & Retrain AI" terlihat "gaada apa-apa terjadi" setelah diklik

### Root cause (audit SUDAH selesai, sudah dikonfirmasi lewat log server asli, BUKAN dugaan)

**Masalah 1 — race condition file model:**
- `nb_trainer.py` menulis `nb_model.pkl` dan `tfidf_vectorizer.pkl` secara NON-ATOMIC (langsung timpa file, tanpa tulis-ke-temp-lalu-rename)
- `evaluation.py` baca file yang sama via `pickle.load()` (baris 118-119) TANPA try/except — kalau kebetulan baca SAAT training menimpa file, crash (`UnpicklingError`/`EOFError`) → exit code non-zero
- Bug terpisah yang juga ditemukan: backend `runEvaluation()` SUDAH kirim `data.detail` (traceback Python asli) di response JSON, tapi frontend JS cuma baca `data.error || data.message` — `data.detail` TIDAK PERNAH ditampilkan. User cuma lihat pesan generik "exit code tidak berhasil" padahal error aslinya sudah dikirim backend.

**Masalah 2 — training genuine sukses, UI tidak kasih tahu:**
- Dikonfirmasi via log Laravel ASLI (bukan reproduksi): job dispatch `11:17:29` → training selesai `11:17:33` → status 200, `accuracy 0.8713`, `f1_macro 0.8698`, `precision_macro 0.8702`, `recall_macro 0.8728`, `train_samples 680`, `test_samples 171`
- Match persis dengan log Flask terpisah di waktu yang sama
- Root cause "kelihatan gaada apa-apa": `syncRetrain()` di JS cuma tampilkan pesan "masuk antrian" begitu job di-dispatch, lalu `loadAnalytics()` dipanggil SEKALI SAJA sebelum job selesai diproses (karena job-nya async lewat queue). TIDAK ADA polling/refresh otomatis setelahnya — user harus refresh manual untuk tahu training sudah selesai.

### FIX 1 — race condition + surface real error — SELESAI, commit `b2afc16`

1. `nb_trainer.py`: fungsi baru `_atomic_pickle_dump()` — tulis ke temp file (`tempfile.mkstemp` di direktori yang sama) lalu `os.replace()` ke nama final, dipakai untuk `nb_model.pkl` DAN `tfidf_vectorizer.pkl`.
2. **Temuan tambahan saat verifikasi (di luar rencana awal, ditambahkan karena bukti langsung):** `os.replace()` sendiri ternyata bisa gagal dengan `PermissionError` (WinError 5) di Windows kalau pembaca lain kebetulan punya file lama terbuka persis di waktu yang sama — dibuktikan lewat uji race presisi (thread writer+reader). Fix: `os.replace()` di-retry singkat (10x, jeda 0.3 detik) sebelum benar-benar menyerah.
3. `evaluation.py`: `pickle.load()` (baris ~118-119 lama) dibungkus fungsi `_load_pickle_with_retry()` — try/except + retry 3x (jeda 0.7 detik) terhadap `UnpicklingError`/`EOFError`/`OSError`. Kalau tetap gagal setelah retry, `sys.exit(1)` dengan pesan jelas ke stdout (bukan traceback mentah).
4. Frontend (`admin_chatbot_management.blade.php`): `runEvaluation()` sekarang menampilkan `data.detail` (bukan cuma `data.error`/`data.message`) saat evaluasi gagal, termasuk styling baru (`whitespace-pre-wrap`, warna merah saat `trainingStatus === 'failed'`) — class Tailwind yang dipakai (`whitespace-pre-wrap`, `break-words`, `overflow-y-auto`, `max-h-40`) dikonfirmasi ADA di bundle `tailwindcss@2.2.19` terkompilasi (lihat Bagian 8 soal risiko dead-class versi ini) sebelum dipakai.

**Verifikasi (bukan simulasi/opini, semua eksekusi nyata):**
- Uji race presisi (4 thread reader tight-loop + 1 thread writer, objek besar untuk melebarkan window): pola LAMA (non-atomic) menghasilkan **240-258 torn read dari ~250-268 percobaan baca (≈96% gagal)**; pola BARU (atomic) — **0 torn read dari 133-161 percobaan baca**, di kondisi identik.
- Uji realistis (bukan sintetis): 400 iterasi `train_naive_bayes_from_csv()` asli berjalan back-to-back di background SAAT BERSAMAAN dengan 10 proses `evaluation.py` asli dijalankan paralel — **0 kegagalan di kedua sisi** (semua 400 write sukses, semua 10 evaluasi sukses exit 0).
- Uji fallback (bukan lagi race, tapi korupsi sungguhan): `nb_model.pkl` sengaja ditimpa data bukan-pickle → `evaluation.py` exit 1 dengan pesan `"ERROR: Gagal memuat nb_model.pkl/tfidf_vectorizer.pkl setelah beberapa percobaan... Detail: UnpicklingError: pickle data was truncated"` — jelas dan spesifik, bukan lagi generik.
- Verifikasi end-to-end LEWAT JALUR ASLI (Laravel feature test `actingAs()` admin memanggil `POST /admin/chatbot-evaluation/run` sungguhan, yang men-spawn `evaluation.py` asli sebagai subprocess — bukan reimplementasi): respons JSON `detail` terbukti berisi pesan Python asli di atas persis. Kasus normal (file dipulihkan) tetap sukses seperti biasa.
- Regression suite 94/94 SAMA, 0 BERUBAH (`regression_baseline_post_bagianA_bagianC_fix.json`).

### FIX 2 — notifikasi training selesai — SELESAI, commit `ad5345a`

**Pendekatan yang dipilih: polling singkat (bukan delay buta).** Alasan: durasi training tidak tetap (bisa beberapa detik untuk dataset kecil, bisa lebih lama), jadi delay tetap berisiko terlalu cepat (masih queued) atau membuat admin menunggu lebih lama dari perlu setelah run yang cepat. Polling terhadap sinyal status nyata (cache key job) lebih reliable.

1. `App\Jobs\ProcessChatbotTraining`: tambah `RESULT_KEY` (cache key terpisah dari `LOCK_KEY` yang sudah ada) — diisi di `failed()` (mencakup SEMUA jalur gagal: Flask offline, exception umum, HTTP non-2xx) dan di akhir `handle()` untuk jalur sukses (menyimpan `model_info` asli dari respons Flask, termasuk `accuracy`).
2. `ChatbotController::trainStatus()` + route baru `GET /chatbot/train/status` (di dalam grup middleware `['auth','admin']` yang sama dengan `/chatbot/train`) — endpoint ringan, cuma baca 2 cache key, kembalikan `{running, result}`.
3. Frontend: `syncRetrain()` sekarang memanggil `pollTrainingStatus()` setelah dispatch sukses (bukan langsung selesai) — polling tiap 3 detik, maksimal ~40x (≈2 menit, jauh di atas durasi training normal). `trainingBusy` tetap `true` (spinner tombol tetap jalan) sampai job BENERAN selesai, bukan langsung lepas begitu job masuk antrian seperti sebelumnya. Saat selesai (`onTrainingFinished()`): sukses → tampilkan akurasi model baru langsung (format `"Training finished — new model accuracy: 87.13%. The model is now active."`, key i18n baru `cb_js_training_done_with_accuracy` id+en); gagal → tampilkan pesan error asli dari job; timeout (>2 menit tanpa update) → pesan jelas menyuruh cek Queue Worker, bukan menggantung selamanya.

**Verifikasi (bukan simulasi, semua eksekusi nyata):**
- Laravel feature test lewat jalur ASLI (`POST /chatbot/train` sungguhan → job asli → Flask asli → `GET /chatbot/train/status` sungguhan, cuma driver queue di-override ke `sync` supaya job selesai dalam siklus request test — job class/controller/Flask 100% sama dengan production): `/chatbot/train/status` melaporkan `running:false`, `result.status:"success"`, `result.model_info.accuracy:0.8713` — cocok persis dengan angka training asli.
- **Verifikasi lewat browser sungguhan** (bukan cuma test otomatis): Laravel dev server + queue worker asli (`php artisan queue:listen --queue=chatbot-training`, driver `database` seperti production, BUKAN `sync`) + Flask asli dijalankan bersamaan; user login manual (Claude tidak mengetik password, sesuai kebijakan keamanan), Claude yang klik tombol "Sync & Retrain AI". Hasil: tombol menunjukkan spinner selama training berjalan, lalu OTOMATIS (tanpa refresh manual) menampilkan **"Training finished — new model accuracy: 87.13%. The model is now active."** di kartu status, plus `Last activity: ... - Training selesai` — persis skenario yang dilaporkan user sebagai "gaada apa-apa terjadi" sebelumnya, sekarang ada indikasi visual jelas.
- Regression suite tidak dijalankan ulang untuk Fix 2 (tidak menyentuh kode Python NLU/retrieval sama sekali — murni Laravel routes/controller/job/Blade+JS + 4 string i18n baru); `php artisan test`/`php -l` dipakai untuk verifikasi sintaks PHP, Blade compile check (`blade.compiler->compileString()`), dan Node `--check` untuk sintaks JS yang diekstrak dari file blade.

### Cara pakai Admin Panel (referensi cepat, untuk sesi baru)
**Update Bagian 13**: `queue:listen` sekarang WAJIB untuk KEDUA tombol (Sync & Retrain AI DAN Run Evaluation) — keduanya jalan async lewat queue `chatbot-training` yang sama sejak Bagian 13. Poin 2-3 di bawah ini historis (kondisi SEBELUM Bagian 10 Fix 1/2 dan Bagian 13), dipertahankan sebagai arsip.

1. Pastikan queue worker jalan dulu (`php artisan queue:listen` atau `start_queue_chatbot.bat`) SEBELUM klik Sync & Retrain AI **ATAU Run Evaluation** (sejak Bagian 13, sebelumnya cuma untuk training).
2. ~~Sync & Retrain AI = training model (async, lewat queue) — SAAT INI tidak ada notifikasi selesai di UI~~ — **FIXED Bagian 10 Fix 2, commit `ad5345a`**: notifikasi + akurasi muncul otomatis begitu selesai.
3. ~~Run Evaluation = ukur performa model aktif (sync, instan) — SAAT INI bisa gagal karena race condition~~ — **FIXED Bagian 10 Fix 1 (`b2afc16`, atomic write) DAN Bagian 13 (`2650ed5`, sekarang async lewat queue juga)**: race condition file model sudah tertutup Fix 1; root cause crash WinError 10106 yang jauh lebih sering (Temuan 1/Bagian 12-13) tertutup lewat migrasi ke queue job. Sekarang async (dispatch+poll), bukan lagi sync/instan.
4. Evaluation Report vs Activity Report = beda fungsi (metrik model vs riwayat chat), BUKAN redundan
5. Training Mode/Primary Action card = teks statis (bukan data live)
6. Chatbot Service/Top Intent card = data live

### Instruksi untuk sesi berikutnya
Fix 1 (`b2afc16`) dan Fix 2 (`ad5345a`) SUDAH selesai dan diverifikasi (lihat detail di atas). Tidak ada tindak lanjut wajib untuk item ini. Catatan kecil kalau ada yang menyentuh area ini lagi: `chat_logs.db`, `nlp_pipeline/evaluation_result.json`, `nlp_pipeline/tfidf_vectorizer.pkl`/`nb_model.pkl` adalah artefak runtime (ditulis ulang tiap kali training/evaluasi jalan) — sudah `modified` di git dari sebelum sesi ini karena eksekusi normal aplikasi, BUKAN bagian dari perubahan kode Fix 1/Fix 2, sengaja tidak di-commit bersama kedua fix ini.

---

## Bagian 11 (sesi ini) — Item #27, #28, BUG-7: audit + fix + verifikasi

Batch dieksekusi langsung (audit → fix → verifikasi → commit per item, tanpa checkpoint tambahan, sesuai instruksi user). **BUG-8 sengaja TIDAK disentuh sama sekali di batch ini** — tetap DITAHAN di backlog (lihat §5).

**Item #27 — NB class `model_info` gap konten — FIXED, commit `7fb8d22`.**
Root cause: sama seperti `registration_info` sebelum item #20 — `model_info` tidak ada di `knowledge_fields`/`responses`/`DEFAULT_ALIAS_MAP`, jadi selalu fallback generik. Audit dulu (bukan asumsi): dikonfirmasi Layer 4 dinamis (`is_model_count/list/status/recommendation_query`) sudah ada dan berjalan SEBELUM NB classifier di `chat()` — query yang akhirnya mendarat di NB class `model_info` sudah gagal semua detector dinamis lebih dulu, jadi alias statis aman diterapkan tanpa menutupi fitur dinamis (dijamin oleh urutan pipeline, bukan kebetulan). Fix: 1 baris alias `"model_info": "client_search_model"` di `DEFAULT_ALIAS_MAP` (`knowledge_retriever.py`) — reuse konten yang SUDAH ADA di `academy_enhanced.json` (`client_search_model`, sebelumnya tidak pernah tersambung ke routing produksi), tidak menulis konten baru. Verifikasi: query vague ("ada model apa aja sih", "gimana caranya lihat model", dst) sekarang dapat jawaban nyata; 4 query dinamis (count/list/status/recommendation) tetap benar lewat DB (verifikasi negatif — tidak ke-alias). Regression suite 93/94 sama, 1 perubahan yang memang disengaja fix ini.

**Item #28 — 2 lokasi hardcoded biaya (`app.py` ~3873, ~4062) — DICEK, DEAD CODE TERKONFIRMASI, TIDAK ADA PERUBAHAN.**
Dikonfirmasi via runtime line-tracing (`sys.settrace`) terhadap 114 query (94 regression suite + 20 probe yang sengaja dirancang memicu keyword lokal unik blok ini, mis. "transfer"/"kartu kredit"/"endorsement"/"reservasi" yang TIDAK ada di `is_sensitive_query()`'s list yang lebih sempit dan sudah reachable) — **0 baris tereksekusi** di kedua range baris tersebut. Sesuai instruksi, TIDAK diubah.

**BUG-7 — typo "romaja"→"remaja" — FIXED, commit `dfdb239`.**
Root cause 2 lapis (sesuai dugaan backlog lama, kini dikonfirmasi & diperbaiki): `DOMAIN_VOCAB` tidak punya "remaja"/"anak"/"kids"/"teens" sama sekali, DAN typo umum kata-kata ini skornya di bawah `TYPO_CORRECTION_THRESHOLD=88` (`QRatio("romaja","remaja")=83.33`, turun sampai 75 untuk "anka"/"kidz"). Audit sebelum fix: simulasi turun threshold global (perlu ~67-75 untuk menangkap semua varian typo ke-4 kata) TERBUKTI TIDAK aman — 38 false positive pada kata sehari-hari umum ("sama"→"saya", "makasih"→"kasih") + 54 kata domain saling tertukar ("harga"→"hari", "bisa"→"biaya"). Fix: threshold global TETAP 88 (tidak diubah); tambah 4 kata ke `DOMAIN_VOCAB` (diverifikasi 0 dampak ke koreksi kata lain pada threshold 88 yang sama) + `TYPO_WHITELIST` baru (exact-match tertutup) untuk varian umum termasuk "romaja". Verifikasi: `/chat` asli untuk "ada model romaja gak" sekarang benar balik 13 model kategori remaja/teens dari database (sebelumnya "model 'romaja gak' tidak ditemukan"). Regression suite 92/94 sama, 2 perubahan disengaja (fix ini + item #27 yang sudah commit lebih dulu).

---

## Bagian 12 (sesi ini) — Temuan 1-4 dari sesi testing manual UI: audit + fix + verifikasi

**Konteks:** user melakukan testing manual lewat browser (`CHATBOT_DEBUG=true` aktif sementara) sambil memantau terminal Flask + Laravel + `laravel.log` secara live, menemukan 4 temuan baru. Root cause masing-masing dikonfirmasi via eksekusi nyata sebelum fix apa pun diterapkan; Temuan 1 & 3 melalui putaran audit-dulu → izin eksplisit → eksekusi.

### Temuan 1 — Run Evaluation gagal 1x (asyncio/_overlapped) — kesimpulan awal SALAH, root cause asli & fix final di Bagian 13
User melaporkan 1x kegagalan "Run Evaluation" dengan traceback terpotong menunjuk `asyncio/__init__.py` baris 43 (`from .windows_events import *`, saat memuat native extension `_overlapped`/`_winapi`) — persis di titik yang sama seperti isu `os.replace()` Windows-native yang ditemukan di Bagian 10 Fix 1. Audit menyeluruh: command PERSIS yang dipakai `evaluationPythonCommands()` (Laravel) dijalankan manual berkali-kali (1x solo + stress test 15x concurrent, 3 proses × 5 ronde) — **SEMUA sukses, exit 0, 0 crash**. Tidak ada file shadowing stdlib (`asyncio.py`/`queue.py`), Flask dan `evaluation.py` memakai Python environment yang PERSIS SAMA (`py -3 app.py || python app.py` di `start_all.bat`), versi joblib 1.4.2 + scikit-learn 1.5.1 + Python 3.12.5 saling kompatibel, `_overlapped.pyd` utuh, disk cukup, Windows Defender real-time protection OFF.

**Kesimpulan awal (diterima user saat itu): "kemungkinan besar gangguan Windows-level sesaat, bukan bug kode — tidak reproducible."** — **TERBUKTI SALAH** setelah kejadian terulang 2x lagi (total 3x). Root cause SEBENARNYA (ditemukan lewat reproduksi live saat verifikasi Fix 1+2 di bawah) dan fix final ada di **Bagian 13**.

### Temuan 2 — "kontak" salah dikoreksi jadi "kontrak" — FIXED, commit `1264f27`
`QRatio("kontak","kontrak")=92.3` (di atas threshold 88) — "kontak" simply tidak ada di `DOMAIN_VOCAB` (bukan dari `TYPO_WHITELIST` BUG-7). Audit sistemik (kata dari keyword list app.py + kata umum sehari-hari) menemukan 5 kasus tambahan pola sama: `models→model`, `mode→model`, `small→mall`, `teen→teens`, `kami→kamis`. Fix: tambah keenam kata ke `DOMAIN_VOCAB`. 0 dampak baru ke koreksi lain (diverifikasi), regression suite 92/94 sama (2 sisanya pre-existing).

### Temuan 3 — Tidak ada mekanisme out-of-domain detection — FIXED, commit `5e1451e` (cleanup training data) + `9645aff` (detector)

**Root cause:** hanya 3 frasa hardcoded persis di `KNOWLEDGE_QUERY_ALIASES` (`apa kabar`, `cuaca hari ini bagaimana`, `siapa presiden indonesia`) yang tertangkap sebelum NB. Query di luar itu (`menteri`/`gubernur`/`ketua`/`direktur` dkk) dipaksa NB pilih 1 dari 10 kelasnya — nyasar ke `homepage_info` confidence **0.97**, SAMA TINGGINYA dengan confidence query legitimate terbaik (jadwal=0.97, halo=0.99) — membuktikan threshold saja tidak bisa membedakan.

**Izin eksplisit training data (dibatasi ketat, TANPA retrain) — commit `5e1451e`:** audit `dataset_prepared.csv` menemukan tepat 2 baris kontaminasi (leak dari contoh EXACT_QA, cocok persis dan 0 hubungan semantik dengan intent-nya): `"siapa presiden indonesia"` berlabel `homepage_info`, `"cuaca hari ini bagaimana"` berlabel `location_info`. Dihapus HANYA 2 baris ini. `"apa kabar"` (2 baris, `greeting`) DICEK juga tapi TIDAK dihapus — itu genuinely sapaan valid (kategori sama dengan "halo"/"hai"), EXACT_QA cuma kasih gaya balasan berbeda, bukan label yang salah. **Model NB TIDAK di-retrain** (perlu izin terpisah).

**Detector baru — commit `9645aff`:** fungsi `is_out_of_domain_query()` (app.py, pola sama `is_sensitive_query()`) — keyword negatif eksplisit (`presiden, menteri, gubernur, ketua, direktur, pilot, suster, dokter, guru, polisi, tentara, cuaca, resep`, sesuai daftar yang diotorisasi user) + regex pola matematika sederhana (`\d+\s*[+*/×÷]\s*\d+`, sengaja TIDAK termasuk `-` karena `normalize_text()` sudah menghapus tanda hubung untuk rentang usia seperti "10-15"). Dicek SETELAH semua detector spesifik gagal (Exact QA, Academy Knowledge, RapidFuzz, Sensitive, Layer 4 Dynamic, bare-name probe), SEBELUM NB classifier — jadi cuma query yang SUDAH gagal semua jalur legit yang bisa kena, tidak bisa menutupi routing yang benar. Respons: pesan `out_of_scope_general` yang sama seperti EXACT_QA (konsisten, bukan teks baru).

**Verifikasi:** 15/16 dari 18 query audit yang sebelumnya nyasar sekarang benar (`out_of_domain_detector`); 0 collision keyword dicek dulu terhadap seluruh app.py + `academy_enhanced.json`; 0 false positive terhadap 22 kata Temuan 4 + regression suite 94 penuh (92/94 sama, 2 perubahan pre-existing dari item #27/BUG-7). Query legitimate serupa struktur ("gimana caranya jadi **model**") tetap benar (tertangkap layer lebih awal, tidak pernah sampai ke detector ini).

**2 dari 18 query TIDAK tertutup** (di luar 13 keyword yang diotorisasi eksplisit, sengaja tidak ditambah tanpa izin baru): `"berapa jumlah planet di tata surya?"` masih nyasar `location_info` 0.87; `"apa ibukota jepang?"` sudah aman sejak awal (`clarification` 0.36, bukan hijack).

### Temuan 4 — Exact-match shortcut kata tunggal — FIXED, commit `9cecb1a`

Reuse mekanisme `KNOWLEDGE_QUERY_ALIASES`/`EXACT_QA` yang SUDAH ADA (sama seperti `"syarat"` → `registration_requirements`) — exact full-message match, dicek jauh lebih awal (~baris 3215) daripada detector Temuan 3 (~baris 3510), jadi urutan pengecekan otomatis benar tanpa kerja tambahan. Entry baru: `admin`/`kontak`/`instagram`/`wa`/`whatsapp` → `contact_admin`; `makasih`/`terimakasih`/`thanks`/`thankyou` → `gratitude` (target baru — `academy_enhanced.json` tidak punya `responses.gratitude`, tambah 1 special-case literal di `resolve_alias_knowledge()` reuse teks yang sudah dipakai `NB_INTENT_RESPONSES`, pola sama seperti `"greeting"` di fungsi yang sama); `kapan` → `schedule_info`.

**"admin" → greeting (confidence 0.44, salah)** — fix otomatis sebagai efek samping alias baru, tidak perlu perubahan terpisah.

**Catatan keputusan untuk "kapan"** (confidence sedang, bukan mutlak): bare "kapan" secara teknis ambigu, tapi jadwal adalah kemungkinan terbesar di domain ini, dan perilaku SEBELUMNYA sudah confidently SALAH (`location_info` 0.89) — bukan netral — jadi perubahan ini strictly lebih baik meski belum 100% pasti benar untuk semua konteks.

**Verifikasi:** 10/10 kata baru benar via `static_dictionary`; re-test 4 query Temuan 3 masih benar (tidak ada konflik ordering); regression suite 92/94 sama (2 pre-existing).

---

## Bagian 13 (sesi ini) — Run Evaluation crash: root cause final & fix arsitektur

Kelanjutan Temuan 1 (Bagian 12) setelah crash terulang ke-2 dan ke-3 kalinya — kesimpulan "transient, tidak reproducible" di Bagian 12 **terbukti salah**.

### Mitigasi awal (retry + lock) — commit `10cee44` + `2650ed5`

Sebelum root cause asli ketemu, 2 mitigasi jaring-pengaman diterapkan dulu di `runEvaluation()`:
- **Retry** (commit `10cee44`): 1x retry (2 percobaan) per command kandidat, jeda 1.5 detik, HANYA kalau exit code gagal DAN output mengandung `asyncio` + (`_overlapped` atau `_winapi`) — tidak memicu untuk kegagalan evaluasi biasa. Diverifikasi deterministik pakai `Process::fake()`: skenario asyncio → tepat 2 invocation (retry kepicu); skenario gagal generik → tepat 4 invocation (sejumlah command kandidat, TIDAK dobel).
- **Lock** (awalnya `EVAL_LOCK_KEY` di controller, lalu dipindah jadi `ProcessChatbotEvaluation::LOCK_KEY` di Bagian 13): `Cache::has()` sebelum jalan, `try/finally` supaya lock selalu lepas (sukses/gagal/exception).

### Root cause final — ditemukan lewat reproduksi LIVE, bukan cuma teori

Saat verifikasi end-to-end "Run Evaluation normal 1x lewat UI" untuk retry+lock di atas, crash asli TERTANGKAP LANGSUNG, 2x berturut-turut, dengan pesan lengkap yang sebelumnya terpotong:

```
OSError: [WinError 10106] The requested service provider could not be loaded or initialized
```

(WSAEPROVIDERFAILEDINIT — kegagalan inisialisasi Winsock service provider.)

**Hipotesis diuji & dikonfirmasi empiris (bukan cuma penalaran arsitektur):**

| Cara spawn command yang PERSIS SAMA | Hasil |
|---|---|
| Klik UI asli (`php artisan serve` menangani request, spawn dari DALAM handler) | **3/3 GAGAL** — WinError 10106 konsisten |
| `php artisan tinker` (CLI terpisah), `php artisan serve` TIDAK jalan | 5/5 sukses |
| `php artisan tinker`, SAAT `php artisan serve` AKTIF jalan bersamaan (tapi tidak lewat dia) | 5/5 sukses |

**Kesimpulan:** bukan `serve` sekadar hidup yang jadi masalah — spesifik proses Python di-spawn **dari dalam** proses `serve` yang sedang menangani request itu sendiri yang bermasalah (kelemahan dikenal PHP built-in dev server di Windows soal warisan handle/socket, BUKAN server produksi seperti Apache/XAMPP). `train()`/`ProcessChatbotTraining` TIDAK PERNAH kena ini karena kerja Python-nya cuma `Http::post()` ke Flask yang SUDAH lama hidup, dipanggil dari `php artisan queue:listen` (proses CLI terpisah) — tidak pernah spawn interpreter baru dari dalam request handler `serve` sama sekali.

### Fix arsitektur — commit `2650ed5`

`runEvaluation()` dipindah mengikuti pola PERSIS `train()`/`ProcessChatbotTraining`:
- **Job baru `ProcessChatbotEvaluation`** (`ShouldQueue`+`ShouldBeUnique`+`WithoutOverlapping`, `LOCK_KEY`/`RESULT_KEY`) — isi `handle()` adalah logic `Process::run()`+retry+parsing hasil yang dipindah VERBATIM dari `runEvaluation()` (cuma output diganti dari `response()->json()` jadi `Cache::put(RESULT_KEY,...)`, logic evaluasi sendiri tidak diubah). Dispatch ke queue `chatbot-training` yang SAMA dengan training (1 worker, tidak perlu proses/terminal baru).
- `evaluationPythonCommands()`/`loadEvaluationResult()` di `ChatbotController` diubah `private`→`public static` (keduanya stateless) supaya job bisa panggil tanpa duplikasi logic.
- `runEvaluation()` sekarang cuma cek lock + dispatch + return 202. Endpoint baru `GET /admin/chatbot-evaluation/status` (`evaluationStatus()`) meniru `trainStatus()`.
- **Penyesuaian penting** (dikonfirmasi lewat klarifikasi sebelum implementasi): karena evaluation & training BERBAGI queue yang sama, job evaluation yang `queued` lama BISA jadi karena training sedang diproses duluan (wajar, worker sibuk) — BUKAN berarti worker mati. `evaluationStatus()` cek `ProcessChatbotTraining::LOCK_KEY` untuk membedakan: `blocked_by_training` (training aktif bersamaan, wajar) vs `stuck_in_queue` (queued >20 detik TANPA training aktif, kemungkinan `queue:listen` mati).
- Frontend: `runEvaluation()` dispatch+poll (pola sama `pollTrainingStatus()`/`onTrainingFinished()`, Bagian 10 Fix 2), pesan berbeda untuk `blocked_by_training` vs `stuck_in_queue` vs timeout akhir (~2 menit).

### Verifikasi (13 poin, semua lewat `php artisan serve` + `queue:listen` aktif bersamaan — kondisi nyata)

1. **5/5 Run Evaluation via UI asli sukses, 0 WinError 10106** (`laravel.log`: 5× "Evaluasi model selesai", 0× "WinError 10106") — dibanding 3/3 gagal sebelum fix.
2. **Lock menolak request bersamaan nyata**: 2 request nyaris simultan (klik + `fetch()` langsung dari console browser, bukan simulasi) → request kedua dapat `409 evaluation_in_progress`; log konfirmasi cuma 1 job yang benar-benar jalan.
3. **`queue:listen` dimatikan**: UI tampilkan *"Evaluation has been queued for over 20 seconds..."* (bukan macet diam-diam), dikonfirmasi via `evaluationStatus()` langsung: `stuck_in_queue:true`. `queue:listen` dinyalakan lagi → job yang tertunda otomatis lanjut diproses dan selesai normal (tidak nyangkut).
4. **Regression suite 94 query**: 92/94 sama, 2 perubahan pre-existing (item #27/BUG-7) — 0 dampak ke chatbot (perubahan murni sisi admin panel Laravel).
5. **`blocked_by_training` skenario nyata**: dispatch training + evaluation nyaris simultan (`fetch()` langsung) → `evaluationStatus()` balas `blocked_by_training:true, stuck_in_queue:false` (BUKAN salah jadi "worker mati").
6. **Evaluation lanjut otomatis setelah training selesai**: ditelusuri lewat `laravel.log` — training dispatch+selesai `19:49:13-14`, evaluation yang tadi mengantri otomatis lanjut jalan dan selesai `19:49:27`, tanpa intervensi manual.

**Catatan operasional baru**: "Run Evaluation" sekarang JUGA butuh `queue:listen` aktif, sama seperti "Sync & Retrain AI" — kalau `queue:listen` mati, evaluasi akan terlihat "queued" terus (dengan pesan jelas, bukan macet diam-diam) sampai worker dinyalakan.

---

## Bagian 14 (sesi ini) — AUDIT GABUNGAN (3 area) + Bagian 1: fix salah-rute query "hari kelas"

Audit murni (tanpa eksekusi) dilakukan lebih dulu untuk 3 area: (1) logika hari kelas, (2) fallback out-of-domain (Bug A/Bug C + rancangan whitelist), (3) kekayaan training data. Ketiganya di-approve terpisah oleh user; **Bagian 1 dieksekusi sesi ini**, Bug A/Bug C/whitelist/BUG-8 masih menyusul di sesi berikutnya (lihat Backlog §5).

### Root cause "ada kelas hari rabu?" → salah jawab lokasi (dua lapis + 1 lapis tambahan yang baru ketahuan)

1. **`is_schedule_query()`** (`app.py`) hanya cek literal `"jadwal", "hari apa", "jam berapa", ...` — tidak menangkap pola `"hari <nama hari spesifik>"` (rabu/senin/dst).
2. **NB tidak pernah bisa output `schedule_info`** — `INTENT_MAP` di `data_preparation.py` melebur `schedule_info` → `location_info` (arsitektur 27 intent → 10 kelas NB), jadi `dataset_prepared.csv` nol baris `schedule_info`; semua frasa bentuk "kelas hari X" justru trained sebagai `location_info`.
3. **Fitur day-comparison SUDAH ADA** di `apply_reasoning()` (`nlu_engine.py`, entity extractor `ENTITY_PATTERNS["hari"]` + reasoning match/mismatch) — tapi hanya dipanggil untuk `intent in ("registration_info","program_info","schedule_info")`, sedangkan intent yang keluar dari NB untuk kasus ini adalah `location_info` (tidak termasuk whitelist), jadi reasoning yang sudah jadi ini tidak pernah kepanggil.
4. **Ditemukan lewat testing tambahan**: `REFINEMENT_RULES` (`nlu_engine.py`) punya rule bernama `"general_to_schedule_info"` tapi `"to_intent"`-nya salah ketik jadi `"location_info"` — pola bug identik di lokasi berbeda, kemungkinan sumber kontaminasi yang sama.

### Fix (commit `bd4113f`)

- `refine_intent()`: boost intent → `schedule_info` kalau entitas `"hari"` (nama hari, dari regex existing) terdeteksi **DAN** kalimat juga menyebut kata jadwal/kelas (`SCHEDULE_CONTEXT_KEYWORDS`) — sengaja disyaratkan dua-duanya supaya kalimat seperti "kalau saya daftar hari senin bisa?" (hari cuma info sampingan, maksud asli registrasi) tidak ikut kebajak.
- `apply_reasoning()`: guard yang sama ditambahkan SEBELUM override teks jawaban (bug tambahan yang ditemukan saat verifikasi — sebelumnya fungsi ini override teks berdasarkan ADA-TIDAKNYA entitas hari saja, tanpa cek relevansi, jadi kalimat seperti "saya lahir hari senin, boleh daftar ga?" ikut dijawab dengan info jadwal kelas yang tidak nyambung).
- `SCHEDULE_CONTEXT_KEYWORDS = ("kelas","jadwal","les","latihan")` + helper `_has_schedule_context()` dipakai BERSAMA oleh kedua fungsi di atas (supaya tidak drift), dengan pencocokan **word-boundary** (regex `\bkata\b`), BUKAN substring — percobaan awal pakai substring `in` ternyata salah tangkap "latihan" di dalam "pelatihan" dan "les" di dalam "selesai" (kata umum di konteks registrasi/program).
- `REFINEMENT_RULES["general_to_schedule_info"]["to_intent"]`: `"location_info"` → `"schedule_info"` (fix typo, item #4 di atas).

### Known limitation yang SENGAJA TIDAK diperbaiki (dicatat, bukan bug tersembunyi)

Kalimat yang genuinely mengandung kata "kelas" tapi maksudnya BUKAN tanya jadwal (mis. *"kemarin hari sabtu saya udah ikut kelas catwalk, tapi kok materinya beda dari yang dijelasin di sini"* — komplain materi, bukan tanya jadwal) tetap ikut memicu jawaban day-comparison ("jadwal Anda di hari Sabtu cocok!") karena kata "kelas" memang ada secara harfiah. Ini keterbatasan heuristik kata kunci yang melekat, butuh disambiguasi intent lebih dalam untuk diperbaiki — di luar scope perbaikan ini, risiko dinilai rendah-frekuensi.

### Verifikasi

- **13 kalimat teraudit** (7 kalimat Bagian A: registration/program/schedule context edge cases + 6 kalimat Tahap 1 awal: rabu/senin/hari-apa-aja/rabu-ga/sabtu/daftar-hari-senin) — semua lolos sesuai ekspektasi setelah kedua temuan diperbaiki.
- **10 kalimat tambahan**: 6 untuk Temuan #1 (2 kalimat × 3 kategori `from_intents` rule yang diperbaiki) + 4 untuk Temuan #2 (PROG3 + varian "pelatihan"/"selesai") — semua benar.
- **Regression suite 94 query**, diisolasi before/after via `git stash` di 4 titik berbeda (setelah boost rule awal, setelah fix Temuan #1+#2, dan sekali lagi dalam kondisi MySQL+Laravel MATI vs HIDUP):
  - Kondisi DB mati: 85 berubah / 9 sama — **set query yang berubah IDENTIK persis** antara kode sebelum & sesudah tiap perubahan (dibuktikan lewat `diff` daftar query, bukan cuma hitungan) → seluruhnya murni `database_realtime` gagal konek (MySQL/Laravel memang mati saat itu), 0 terkait hari/jadwal.
  - Kondisi DB hidup (MySQL `xampp/mysql_start.bat` + `php artisan serve` dinyalakan khusus untuk verifikasi ini): **92 sama / 2 berubah** — 2 sisanya (`"usia berapa saja model yang terdaftar"` dan `"ada model romaja gak"`) dikonfirmasi PRE-EXISTING lewat isolasi before/after yang sama (identik dengan/tanpa fix Bagian 1), tidak terkait perubahan ini.
- **0 regresi tak terduga** ke 94-query suite dari seluruh rangkaian fix Bagian 1.

### Bug A (sesi ini) — varian jawaban "kelebihan/keunggulan" academy, terpisah dari framing "manfaat"

`is_benefit_query()` (app.py) sudah lama menyamakan kata "kelebihan"/"keunggulan" dengan "manfaat"/"keuntungan" sebagai alias satu intent (`benefits_joining`) — itu SUDAH BENAR untuk routing intent. Masalahnya di KONTEN: ketiga varian jawaban `benefits_joining` yang ada semuanya berframing "manfaat pribadi ikut" (pelatihan, portofolio, kepercayaan diri), tidak ada yang berframing "apa yang membedakan/unggul dibanding tempat lain" — jadi "kelebihan academy ini apa?" (pertanyaan gaya diferensiasi) dan "apa manfaat ikut academy ini?" (pertanyaan gaya manfaat pribadi) dijawab dengan konten yang sama.

**Fix:** tambah 1 varian baru (bukan mengganti yang lama) di `academy_enhanced.json` → `responses.benefits_joining.id`:

> "Kelebihan dan keunggulan academy ini dibanding tempat lain ada pada program pelatihan yang terstruktur serta bimbingan langsung dari coach berpengalaman di industri modeling, sehingga banyak yang pilih tempat ini untuk membangun portofolio dan berkembang secara profesional dengan jalur yang jelas."

Kata "academy ini", "keunggulan", dan "pilih" sengaja ditulis literal (bukan disinonimkan) supaya `score_query_similarity()` (token+fuzzy overlap di `knowledge_retriever.py`) bisa membedakan varian ini dari varian manfaat lama untuk query bergaya "kelebihan/keunggulan/kenapa pilih" — proses drafting melalui 4 iterasi kata (draft awal → tweak "academy ini" → tambah "keunggulan"/"pilih" → kurangi pengulangan) sebelum menang jelas di 4 query target sekaligus tetap kalah di 2 query manfaat eksplisit.

**Known/accepted behavior (BUKAN bug):** 2 dari 8 query uji — *"keuntungan join academy ini apa"* dan *"mengapa academy ini bagus"* — menghasilkan **skor seri persis** antara varian baru dan varian manfaat lama (~50/50 lewat `random.choice` tie-break di `select_best_variant()`, sama seperti mekanisme variant-tie yang sudah ada untuk `about_academy`/`registration_requirements`/`homepage_info`/`schedule_info`). Ini terjadi karena kedua query mengandung frasa literal "academy ini" yang JUGA ada di varian manfaat lama #3 — dan tidak bisa dihindari tanpa mengubah varian lama (di luar scope, sesuai instruksi awal "tambah, jangan ganti"). Diterima sebagai trade-off yang wajar karena makna kedua query itu sendiri ambigu (menyebut "academy ini" secara eksplisit, bukan cuma "manfaat" murni).

**Verifikasi:**
- 8 query (4 target kelebihan/keunggulan/dibanding/kenapa-pilih, 2 manfaat eksplisit, 2 ambigu) dites 20x panggilan langsung dari file (bukan simulasi) — 4 target 20/20 varian baru, 2 manfaat eksplisit 0/20 varian baru (tetap varian lama), 2 ambigu campur (11/20 dan 9/20) sesuai ekspektasi tie.
- Regression suite 94 query, diisolasi before/after (kondisi MySQL+Laravel aktif): 92 sama/2 berubah, set query yang berubah identik dengan sebelum Bug A (2 anomali pre-existing yang sama, `usia berapa saja model yang terdaftar` & `ada model romaja gak`) — 0 regresi tak terduga.
- Commit: `0a0e9ee`.

### Bug C Tahap A (sesi ini) — guard terpusat out-of-domain untuk SEMUA checker `is_*_query()` yang rentan

Kelanjutan dari root cause Bug C ("cara daftar jadi pilot" match `is_registration_steps_query()` duluan lewat substring "cara daftar", sebelum Layer 4c out-of-domain detector sempat jalan) — audit diperluas ke SEMUA fungsi `is_*_query()` di `app.py` untuk cek pola short-circuit yang sama.

**Audit (sebelum eksekusi apa pun):** dari ~27 fungsi `is_*_query()`, yang benar-benar rentan adalah yang dipanggil DI ALUR UTAMA sebelum Layer 4c (baris ~3530) — 13 fungsi: `is_registration_steps_query`, `is_registration_requirements_query`, `is_schedule_query`, `is_location_query`, `is_program_query`, `is_benefit_query`, `is_photo_upload_query`, `is_technical_support_query`, `is_sensitive_query`, `is_become_model_query`, `is_model_count_query`, `is_model_list_query`, `is_model_recommendation_query`, plus 1 lambda inline (checker `contact_admin` di `topic_handlers`). Dikonfirmasi empiris satu-satu (bukan cuma baca kode) — semua match untuk kalimat pola "frasa akademi generik + profesi/topik OOD" (mis. "syarat jadi pilot apa aja", "jadwal tes masuk jadi pilot", "apa keuntungan jadi pilot").

**Temuan tak terduga saat audit**: `is_technical_support_query()` awalnya dinilai AMAN dari baca kode (kelihatannya butuh 2 sinyal independen: `strong_signals` AND `TECHNICAL_SUPPORT_KEYWORDS`) — setelah DITES, ternyata `strong_signals` adalah SUBSET dari `TECHNICAL_SUPPORT_KEYWORDS`, jadi satu kata bare seperti "otp"/"login" saja sudah cukup memicu keduanya sekaligus. Bukti kenapa verifikasi empiris tidak boleh diganti dengan pembacaan kode saja.

**10 fungsi lain** (`is_greeting_query`, `is_about_academy_query`, `is_homepage_info_query`, `is_academy_definition_query`, `is_academy_field_query`, `is_academy_founded_query`, `is_academy_purpose_query`, `is_about_query`, `is_contact_admin_query`, `is_owner_query`) dikonfirmasi **AMAN** — hanya dipanggil di blok "Secondary safety net" (baris ~3641+) yang baru jalan SETELAH Layer 4c sudah dapat kesempatan `return` duluan; tidak disentuh. `is_bare_model_name_query` juga aman (DB-driven, cocok hanya nama model live, bukan kata generik).

**Fix — decorator terpusat, bukan tambal manual per fungsi:**
```python
def _reject_if_out_of_domain(checker_fn):
    def wrapped(q, *args, **kwargs):
        if is_out_of_domain_query(q):
            return False
        return checker_fn(q, *args, **kwargs)
    return wrapped
```
Ditempel via `@_reject_if_out_of_domain` ke 13 fungsi di atas; lambda `contact_admin` di-wrap manual (`not is_out_of_domain_query(q) and ...`). **Sengaja TIDAK memindahkan pengecekan OOD ke paling depan pipeline** — `is_out_of_domain_query()` adalah blacklist substring polos tanpa syarat posisi, dan beberapa katanya cukup generik (`ketua`, `direktur`, `guru`) sehingga kalau diberi hak veto mutlak di paling depan (sebelum SEMUA detector spesifik dicoba), berisiko salah-tolak query akademi asli yang kebetulan pakai kata itu. Pendekatan guard-per-checker mempertahankan urutan prioritas lama (detector spesifik tetap dicoba duluan) tapi otomatis kalah kalau query JUGA mengandung kata OOD.

**Verifikasi:**
- 11 kalimat bug nyata (dari 13 fungsi, minus 2 kasus homograf `model`) — semua sekarang `return False`, tidak lagi menang duluan.
- 3 fungsi `model_count`/`model_list`/`model_recommendation`: kasus homograf OOD ("ada berapa model pesawat yang dipakai pilot") sekarang `False`; 8 query SAH ("rekomendasi model untuk pemula", "model remaja", "berapa model aktif", dll) tetap `True` — tidak ada regresi. Satu False-positive ditemukan ("ada model apa aja") tapi dikonfirmasi PRE-EXISTING lewat isolasi `git stash` (sudah `False` sebelum fix ini juga, gap kata "aja" vs "saja" di keyword list — di luar scope Bug C, dicatat sebagai temuan terpisah).
- Regression suite 94 query, diisolasi before/after (MySQL+Laravel aktif): 92 sama/2 berubah, set identik dengan sebelum fix (2 anomali pre-existing yang sama) — 0 regresi tak terduga.
- 18 query OOD (rekonstruksi representatif dari 13 kategori kata Temuan 3 + pola matematika + 2 kasus terdokumentasi tidak tertutup): 16/18 tetap tertolak benar via `is_out_of_domain_query`, 2 sisanya (`"berapa jumlah planet di tata surya?"`, `"apa ibukota jepang?"`) tetap sama seperti sebelumnya (bukan regresi baru). Bonus: `"syarat jadi tentara apa aja"` yang SEBELUM fix ini akan salah kena `is_registration_requirements_query`, sekarang benar lolos ke OOD detector.
- Temuan 4 (`admin`/`kontak`/`kapan` dkk): dikonfirmasi tetap resolve lewat `EXACT_QA` (dibangun dari `KNOWLEDGE_QUERY_ALIASES`), mekanisme yang berjalan JAUH sebelum semua checker yang di-decorate — tidak mungkin bentrok secara arsitektur, dikonfirmasi juga lewat cek langsung 10 kata tetap ada di `EXACT_QA`.
- Commit: `23634ac`.

**Tahap B (domain-relevance floor):** dieksplorasi, terbukti TIDAK LAYAK, DITUTUP tanpa implementasi — lihat bagian tersendiri di bawah.

### Gap "aja"/"saja" + normalize_informal() + ask-back kategori model (sesi ini)

Muncul dari verifikasi Bug C Tahap A: "ada model apa aja" ternyata `False` di `is_model_list_query` padahal "ada model apa saja" `True`. Audit lebih lanjut menemukan ini BUKAN cuma 1 gap — 12 kemunculan frasa "apa saja" tersebar di 4 lokasi (`is_registration_requirements_query`, knowledge fields `programs_info`, `is_program_query`, `is_model_list_query`), semua hanya menulis bentuk formal "saja" tanpa varian "aja". **Root cause sistemik**: `normalize_text()` di `app.py` cuma lowercase + hapus tanda baca, TIDAK ada normalisasi slang/informal sama sekali — beda dengan `SYNONYM_MAP` di `nlu_engine.py` yang cuma dipakai internal di sana, tidak memengaruhi checker `is_*_query()` di `app.py`.

**Fix 1 — `normalize_informal()`, commit `6282c46`:** kamus kata informal→formal (`aja→saja`, `ga/gak/nggak→tidak`, `gimana/gmn→bagaimana`, `yg→yang`, `sdh/udah→sudah`, `bs→bisa`, `jd→jadi`, `km/kmu→kamu`, dll — diambil selektif dari `SYNONYM_MAP`/`SLANG_MAP` yang sudah ada untuk konsistensi), dipanggil SEKALI di titik masuk pipeline (setelah typo correction, sebelum semua checker `is_*_query()`), bukan ditambal manual per fungsi. **WAJIB word-boundary** (`\bkata\b`) — sempat ketahuan lewat audit bahwa substring polos akan merusak **"remaja"** (mengandung substring "aja") dan **"harga"** (mengandung substring "ga"), dua kata inti domain ini. **"buat"/"bwt" SENGAJA dikecualikan** — ambigu "untuk" vs "membuat", dan `nlu_engine.py` sendiri sudah memetakan `"buat":"untuk"` di `SYNONYM_MAP`-nya tapi itu TIDAK otomatis aman dipakai di sini: dikonfirmasi konkret `is_registration_steps_query("cara buat akun")` akan berhenti match kalau "buat" dipetakan jadi "untuk" (jadi "cara untuk akun"). "utk" tetap masuk karena murni singkatan "untuk" saja (bukan singkatan "buat"). "km"→"kamu" disertakan konsisten dengan precedent `SYNONYM_MAP`, dengan catatan eksplisit di kode: aman untuk domain ini SEKARANG (tidak ada fitur jarak/km), bukan aman selamanya.

**Fix 2 — ask-back kategori, commit `9948b82`:** ditemukan lewat audit bahwa `handle_model_list()` untuk query TANPA filter kategori/kota/status/usia (mis. "ada model apa saja") langsung DUMP hingga 12 dari 22 model — bukan tanya balik seperti dugaan awal. Ditambah cabang baru: kalau `filters` benar-benar kosong, kembalikan pertanyaan kategori dulu. **Opsi TANPA state/sesi** (disetujui eksplisit) — tidak menyentuh `ConversationMemory`/Clarification Engine yang dilindungi; user diarahkan mengetik ulang dengan kata kunci kategori (sudah otomatis ditangani `extract_model_filters()` yang ada). Trade-off yang disadari dan diterima: kalau user balas singkat "remaja" saja (tanpa kata "model"), tidak otomatis tersambung — true multi-turn butuh menyentuh Clarification Engine, di luar scope, perlu izin terpisah kalau nanti diinginkan.

**Verifikasi:**
- 4 gap "aja" yang teridentifikasi (`model`/`kelas`/`pelatihan`/`syarat` apa aja) — semua benar via simulasi `normalize_text → typo_correction → normalize_informal`.
- Word-boundary safety: "kategori remaja", "berapa harga pendaftaran", "model remaja", "ada berapa model remaja" — semua TETAP utuh, tidak rusak jadi "remsaja"/"hartidak".
- 11 kalimat bug OOD (Bug C Tahap A) + 18 query OOD lama — konsisten, 0 hijack baru.
- Temuan 4 (admin/kontak/instagram/wa/whatsapp/makasih/terimakasih/thanks/thankyou/kapan) — 10/10 tetap resolve via `EXACT_QA`, tidak terganggu.
- Bagian 1 (logika hari, 6 kasus) + Bug A (kelebihan academy, 8 query) — tidak ada regresi.
- Regression suite 94 query, diisolasi before/after (MySQL+Laravel aktif): 92 sama/2 berubah, set identik dengan sebelum fix (2 anomali pre-existing yang sama) — **0 regresi tak terduga**, meski perubahan ini menyentuh titik paling awal pipeline (berpotensi menyentuh SEMUA query).
- Ask-back: "ada model apa aja"/"ada model apa saja" → konsisten dapat ask-back; "model remaja apa aja"/"ada model anak-anak apa saja" → tetap dump sesuai kategori, tidak ikut ke-ask-back.

### Tahap B — domain-relevance floor: DIEKSPLORASI, TERBUKTI TIDAK LAYAK, DITUTUP (sesi ini, TANPA implementasi kode)

**PENTING dibaca sebelum ada yang mencoba pendekatan serupa lagi di masa depan** — ini murni riset/desain, tidak ada kode yang ditulis atau diubah untuk bagian ini.

**Rencana awal** (dari audit gabungan Bagian 2): pakai `_score_field()` + `score_query_similarity()` yang SUDAH ADA di `knowledge_retriever.py` (biasanya dipakai untuk ranking variant jawaban) untuk menghitung "skor kemiripan domain" sebuah query terhadap SELURUH `knowledge_fields` + `keywords` di `academy_enhanged.json` sekaligus, lalu tolak query dengan skor di bawah threshold tertentu — sebagai lapis TAMBAHAN sebelum blacklist `OUT_OF_DOMAIN_KEYWORDS`, mengurangi ketergantungan pada daftar kata manual yang "gampang ketinggalan" (audit awal, Bagian 2).

**Uji empiris (bukan cuma teori)** — dihitung `domain_score` (skor terbaik gabungan `_score_field` lintas semua `knowledge_fields` + `score_query_similarity` lintas semua `keywords` bag) untuk:
- **94 query regression suite** (representasi query legitimate) → skor **MIN = 0.2576** ("status model Nikita Wilmer Chung Steyz")
- **18 query OOD** (dari kategori Temuan 3 + pola matematika) → skor **MAX = 0.7929** ("1+1 berapa")

**Hasil: TERBALIK, bukan sekadar "tidak ada celah aman".** Skor OOD tertinggi (0.79) jauh MELEBIHI skor legitimate terendah (0.26). Contoh konkret paling mencolok:

| Query OOD | domain_score | Kenapa tinggi |
|---|---|---|
| "1+1 berapa" | 0.7929 | Kata "berapa" muncul di HAMPIR SEMUA keyword bag domain (harga, jadwal, jumlah model, dll) |
| "cara jadi guru" | 0.7759 | Struktur "cara jadi X" secara leksikal sangat mirip "cara jadi model" (keyword `become_model_info`), terlepas dari X-nya apa |
| "cara jadi pilot" | 0.7629 | Sama — pola "cara jadi X" |
| "cara jadi suster"/"polisi"/"dokter" | 0.7509 | Sama |
| "cara jadi tentara" | 0.7398 | Sama |

Sementara query legitimate yang skornya rendah (0.26-0.28) adalah query soal `model_status`/`model_list`/`sensitive_intent`/`technical_support` — intent-intent ini **tidak punya `knowledge_fields` sama sekali** di `academy_enhanced.json`, jadi skornya cuma mengandalkan kemiripan kata umum yang lemah.

**Root cause kegagalan pendekatan ini**: `_score_field()`/`score_query_similarity()` (RapidFuzz token overlap + fuzzy ratio) adalah pengukur **kemiripan leksikal/struktural**, BUKAN pemahaman makna. Pola kalimat "cara jadi X" akan SELALU mirip secara struktural dengan "cara jadi model" berapa pun nilai X-nya (pilot/dokter/guru/dst) — ini PERSIS akar masalah yang sama yang membuat NB confidence tidak reliabel untuk deteksi OOD (`"siapa menteri indonesia"` → `homepage_info` confidence 0.97, ditemukan di Temuan 3) — cuma sekarang terbukti mekanisme scoring yang tadinya diharapkan jadi PENGGANTI/PELENGKAP blacklist justru punya kelemahan struktural yang SAMA, bahkan lebih ekstrem untuk pola "cara jadi X" (yang notabene salah satu pola OOD paling umum & paling berbahaya di seluruh audit sesi ini).

**Sudah dicoba beberapa variasi sebelum menyimpulkan gagal** (bukan cuma 1 percobaan): skor field-only (gagal, banyak intent legitimate tidak punya `knowledge_fields`), kombinasi AND field+keyword (gagal, sebab yang sama), tidak ditemukan kombinasi/threshold manapun yang aman.

**KEPUTUSAN (disetujui user): Tahap B DIBATALKAN, tidak diimplementasikan.**
- Pendekatan yang DIPERTAHANKAN sebagai satu-satunya lapis OOD detection: **Bug C Tahap A** (blacklist `OUT_OF_DOMAIN_KEYWORDS` + decorator `_reject_if_out_of_domain` di 13 titik + 1 lambda).
- Topik OOD baru ke depannya ditangani **REAKTIF**: begitu ada laporan/temuan topik baru yang lolos, diinvestigasi lalu ditambahkan ke `OUT_OF_DOMAIN_KEYWORDS` — pola yang SUDAH TERBUKTI jalan sepanjang Temuan 3 dan Bug C Tahap A.
- **JANGAN coba pendekatan "domain-relevance floor via lexical/fuzzy scoring" lagi di masa depan** tanpa scoring SEMANTIK (embedding, bukan token/fuzzy overlap) — investasi jauh lebih besar (dependency baru, kemungkinan butuh model embedding), di luar scope proyek skripsi ini kecuali ada kebutuhan yang benar-benar mendesak.
- Efek samping ke ask-back kategori model (Fix 2 di atas) TIDAK relevan lagi karena Tahap B tidak jadi diimplementasikan — tapi utk referensi: seandainya diimplementasikan, domain-floor akan ditaruh di posisi `is_out_of_domain_query` sekarang (SETELAH Layer 4 Dynamic Query), jadi "ada model apa aja" tidak akan pernah sampai ke situ (sudah keburu ditangkap `is_model_list_query()` + ask-back duluan).

**Known limitation baru yang ketahuan selama penutupan Tahap B (dicatat, TIDAK dikerjakan sekarang — backlog terpisah):** `OUT_OF_DOMAIN_KEYWORDS` sejauh ini cuma mencakup kategori **PROFESI** (`presiden`, `menteri`, `gubernur`, `ketua`, `direktur`, `pilot`, `suster`, `dokter`, `guru`, `polisi`, `tentara`) + `cuaca`/`resep`. Kategori **TEMPAT/BISNIS lain** (mis. `bengkel`, `salon`, `warung`, `bengkel las`, `toko`, dst — pertanyaan bergaya "cara buka X"/"syarat buka X" untuk bisnis tidak terkait modeling) BELUM tercakup sama sekali. Karena blacklist ini murni reaktif (ditambah begitu ada laporan/temuan konkret), kata di luar kategori profesi berpotensi lolos sampai ada bukti nyata yang melaporkannya — sama seperti pola Temuan 3 & Bug C Tahap A sebelumnya, bukan kegagalan baru, cuma cakupan yang belum diuji untuk kategori ini.

### BUG-8 (sesi ini) — filter tema rekomendasi model: 9 tema existing + 24 tema baru, phrase-priority matching

**Root cause:** `handle_model_recommendation()` (handler AKTIF, Layer 4 Dynamic Query) tidak pernah memakai tema sebagai kriteria apapun — cuma 4 kondisi hardcoded (`"anak"+"laut"`, `"anak"+"remaja"`, `"anak"`, `"remaja"`) untuk teks intro; tema lain (termasuk "tema laut" TANPA "anak", atau tema di luar itu) jatuh ke teks generik + shortlist tidak difilter tema sama sekali. Dibuktikan konkret: `handle_model_recommendation("...tema laut")` dan `handle_model_recommendation("...tema fiksi")` menghasilkan reply **IDENTIK** sebelum fix.

**Aset reusable yang ditemukan tidak terpakai:** `detect_recommendation_theme()` + `model_recommendation_responses` (9 tema: `kids_teens`, `sea_beach`, `fashion_show`, `formal`, `catalog_kids`, `beauty`, `casual`, `brand`, `shortlist`) sudah lengkap sejak lama tapi cuma dipanggil di kode fallback ("Secondary safety net") yang tidak pernah tereksekusi untuk `model_recommendation` (sudah kalah duluan oleh handler aktif). Reuse langsung, tidak bikin mekanisme baru.

**24 tema baru ditambahkan** (total 33 tema didukung): `sporty`, `wedding`, `traditional`, `luxury`, `street`, `korean`, `summer`, `swimwear`, `hijab`, `ecommerce`, `vintage`, `party`, `maternity`, `graduation`, `corporate`, `editorial`, `music_video`, `minimalist`, `school`, `teen_style`, `casual_daily`, `sportwear_premium`, `campaign_print`, `kids_fashion`. Teks tiap tema ditulis dengan **struktur kalimat bervariasi** (bukan template search-replace 1 pola dengan 3 kata diganti) — permintaan eksplisit setelah draft pertama ditolak karena berisiko sama seperti masalah scoring di Bug A/Tahap B (struktur kalimat yang nyaris identik antar variant rawan salah dibedakan `select_best_variant()`).

**Pola desain baru — phrase-priority matching** (`_THEME_PHRASE_PRIORITY`, precompute sekali saat modul load): frasa 2+ kata dicek DULU (terpanjang ke terpendek), baru kata tunggal, semua pakai **word-boundary wajib** (`\bfrasa\b`). Ditemukan 5 tumpang tindih kata kunci sebelum implementasi (bukan setelah): `casual` vs `casual harian`/`casual_daily`, `formal` vs `formal kerja`/`corporate`, `campaign`/`brand` vs `campaign_print`, `katalog` vs `katalog online`/`ecommerce`, `sport` vs `sportwear`/`sportwear_premium` — semua resolve otomatis lewat pola ini, tanpa perlu urutkan manual per-pasangan dan tahan untuk tema tambahan di masa depan. Kombinasi khusus `anak`+`remaja` (untuk `kids_teens`/`sea_beach`) tetap jadi pengecekan PALING AWAL seperti sebelumnya, tidak diubah.

**4 skenario ditangani** di `handle_model_recommendation()`:
1. Tema tidak disebut sama sekali → perilaku lama (`filter_desc` kalau ada filter kategori/kota, atau teks generik).
2. Tema dikenal (salah satu dari 33) → teks tema lengkap dari `model_recommendation_responses`, disisipi nama model asli dari shortlist kalau ada (bukan digabung dengan penutup lama "Admin kami siap membantu..." lagi karena teks tema sudah lengkap dengan penutup sendiri).
3. Tema disebut (`"tema X"`) tapi X tidak dikenal DAN tidak kena blacklist (mis. `"tema vintage2000"`) → tetap fallback seperti skenario 1, TIDAK ditolak.
4. Tema disebut, X kena `OUT_OF_DOMAIN_KEYWORDS` (reuse Bug C Tahap A, bukan blacklist baru) → diarahkan ke respons out-of-domain yang sudah ada.

**2 bug ditemukan+diperbaiki SAAT verifikasi** (bukan lolos ke commit — bukti kenapa verifikasi wajib, bukan cukup baca kode): (a) kata "sporty" lupa dimasukkan sebagai kata kunci temanya sendiri (cuma "olahraga"/"sport"/"atletik"/"activewear"); (b) `"campaign brand"` sebagai trigger `campaign_print` ternyata terlalu generik — nyaris sama dengan cara natural bilang "campaign" untuk brand apapun, jadi malah mencuri dari tema `brand` biasa (`"model untuk campaign brand kami"` salah kena `campaign_print`, seharusnya `brand`) — dihapus dari trigger, `campaign_print` tetap bisa dipicu lewat `"iklan cetak"`/`"billboard"` yang sudah cukup spesifik. Juga: `"remaja"` SENGAJA TIDAK dipakai sebagai trigger bare `teen_style` (meski awalnya diusulkan) karena bentrok dengan perilaku lama `"model remaja"` yang harus tetap valid sebagai query kategori biasa, bukan tema baru.

**Verifikasi:**
- Semua 33 tema (9 lama + 24 baru), masing-masing 1 query — semua dapat teks tema yang tepat (bukan generik lagi).
- 5 pasangan overlap yang diidentifikasi di atas — phrase-priority terbukti memilih tema yang tepat sesuai frasa yang disebut.
- Word-boundary: `"saya cari model buat produk sportwear"` → `sportwear_premium` (BUKAN `sporty`) — terbukti bekerja.
- Tema tidak dikenal tapi wajar (`"tema vintage2000"`, `"tema alien retro futuristik"`) → tetap fallback, TIDAK ditolak.
- Tema kena blacklist (`"tema dokter"`, `"tema pilot"`) → diarahkan ke respons out-of-domain (`source=out_of_domain_detector`).
- Regression suite 94 query, diisolasi before/after (MySQL+Laravel aktif): **87 sama / 7 berubah** — 2 di antaranya pre-existing (anomali lama, tidak terkait), **5 terkait BUG-8**: 3 adalah PEMBUKTIAN fix bekerja (`"rekomendasi model untuk tema laut"` dan `"tolong rekomendasikan model hijab"` sekarang dapat teks tema yang benar alih-alih generik; `"cari model untuk produk anak"` dapat teks `catalog_kids` yang lebih spesifik), 2 sisanya (`"saya butuh model remaja"`, `"rekomendasi model remaja"`) wording berubah (dari frasa hardcoded lama ke frasa berbasis `filter_desc`) tapi info & intent & source & daftar model yang ditampilkan tidak berubah — konsekuensi dari menghapus logic hardcoded lama sesuai rencana yang disetujui ("gantikan logic intro hardcoded 4-kondisi"), dilaporkan transparan ke user dan diterima.
- Commit: `8414162`.

### 6 Temuan dari testing manual (sesi ini)

Audit lanjutan setelah BUG-8, dari testing manual live. 4 dari 6 dieksekusi (Temuan 4 boleh langsung; Temuan 1, 2+3+5, 6 setelah approval per-temuan).

**Temuan 1 — "benefit" (Inggris) salah dapat varian kelebihan, bukan manfaat.** Root cause: kata "benefit" tidak ada literal di varian manfaat manapun, kalah skor lexical ke varian kelebihan (Bug A) yang kebetulan lebih mirip struktur kalimat. Fix: tambah `"(benefit)"` ke 2 varian manfaat. **Ditemukan tambahan saat verifikasi**: 1 dari 2 alias "benefit" yang sudah terdaftar di `KNOWLEDGE_QUERY_ALIASES` ternyata skornya **seri persis** (0.5685=0.5685) antara varian manfaat #3 dan kelebihan — kebetulan menang manfaat saat itu, tapi random di restart berikutnya (`select_best_variant()` pakai `random.choice` saat seri, EXACT_QA dibangun sekali saat modul load lalu di-cache). Ditambah `"(benefit)"` juga ke varian #3 supaya deterministik. Diverifikasi 20x/20x stabil untuk semua kombinasi. Commit: `86d3f75`.

**Temuan 2 & 3 — "semua model"/"keseluruhan model"/"model" sendirian nyasar ke NB clarification generik.** Root cause: `is_model_list_query()` butuh frasa hardcoded spesifik ATAU filter kategori/kota yang bisa diekstrak `extract_model_filters()` — ketiganya tidak memenuhi keduanya, jatuh ke NB (`model_info`, confidence 0.489 < threshold 0.55) → `low_confidence`. Root cause LEBIH DALAM ditemukan di `rank_clarification_candidates()` (`nlu_engine.py`, **Clarification Engine yang dilindungi**): begitu intent didowngrade jadi `"low_confidence"`, tebakan NB asli **dibuang total**, tidak pernah masuk candidate pool — fallback jatuh ke `CLARIFICATION_TOPIC_GROUPS['default']` (`registration_info`/`location_info`/`program_info`), generik untuk SEMUA intent yang di-downgrade, bukan cuma model. **Clarification Engine TIDAK disentuh** — fix dilakukan di `app.py` (Layer 4) sebelum NB sempat dipanggil sama sekali.

**Temuan 5 — bedakan perintah eksplisit "semua/keseluruhan" vs kalimat ambigu.** Keputusan user: `"tampilkan semua model"` dkk → langsung dump; `"tampilkan model"` (tanpa semua/keseluruhan) → tetap ask-back tapi 3 opsi (remaja/anak/keseluruhan). Dibuktikan: contoh Temuan 5 sendiri (`"tampilkan model"`, `"tampilkan semua model"`) JUGA belum match `is_model_list_query()` — jadi Temuan 5 butuh fix Temuan 2/3 lebih dulu, digabung jadi 1 fix.

**Fix gabungan Temuan 2+3+5** (commit `4bdc703`):
- `is_model_list_query()`: buang kata kerja/filler generik (`tampilkan`/`lihat`/`kasih`/`coba`/`mau`/`bisa`/`tolong`/`minta`/`kirim(kan)`) + `semua`/`keseluruhan`/`daftar`/`dong`/`ya`/`deh`/`nih` dari pesan; kalau tersisa cuma `"model"` → match. Menangkap "model", "semua model", "tampilkan model", "tampilkan semua model", dst sekaligus.
- `handle_model_list()`: tambah `explicit_all_request` (word-boundary `semua`/`keseluruhan`) — kalau ada, skip ask-back (dibuat sesi sebelumnya), langsung dump. Kalau tidak, ask-back 3 opsi (sebelumnya 2).
- Diverifikasi: semua kombinasi (ask-back vs dump) sesuai ekspektasi; verifikasi negatif (query berkategori) tidak ikut ke-ask-back.

**Temuan 4 — simbol strip "—" di teks ask-back.** Diganti jadi ":" (lebih natural). Commit: `3324811`.

**Temuan 6 — "apa kabar" jadi fallback dingin, bukan sapaan ramah.** Root cause: "apa kabar" sudah terdaftar di `KNOWLEDGE_QUERY_ALIASES` tapi mapping ke `"out_of_scope_greeting"` (teks statis dingin), bukan `"greeting"`. **Dicek dulu** (syarat approval user) apakah ada alasan desain sengaja: git log app.py cuma 1 commit monolitik awal (tidak ada histori spesifik untuk baris ini); `AUDIT_PROGRESS.md` cuma menyebut "apa kabar" deskriptif sebagai bagian dari 3 alias awal sebelum detector OOD sistematis (Temuan 3) dibangun — TIDAK ada justifikasi desain. Disimpulkan technical debt tahap awal, bukan keputusan sengaja → lanjut fix. Dipindah ke `"greeting"`, otomatis dapat `_build_time_aware_greeting()` yang sudah ada (dinamis, time-aware, bukan teks statis baru). Juga dihapus dari `static_intents["out_of_scope"]["keywords"]` (mekanisme cadangan terpisah, ditemukan saat implementasi) supaya konsisten. Commit: `2c1cd71`.

**Verifikasi gabungan (semua 4 fix yang dieksekusi):** regression suite 94 query, diisolasi before/after (MySQL+Laravel aktif): 87 sama/7 berubah, set identik dengan sebelum keempat fix ini (7 anomali pre-existing dari BUG-8, tidak ada tambahan) — 0 regresi tak terduga.

### Tahap 1 (sesi ini) — Perluasan training data NB (660 kalimat, 10 intent) + retrain + 2 bugfix

**Perluasan data.** 660 kalimat baru (bukan 665 seperti rencana awal — draft `technical_support` yang sudah disetujui ternyata cuma berisi 80 kalimat aktual, bukan 85 seperti label section "Detail/kalimat panjang (20)" yang salah hitung, cuma 15 butir; dikonfirmasi ke user, diterima sebagai target rentang bukan angka pasti) dimasukkan ke sumber yang benar sesuai temuan Bagian 3: `faq.json` (`gratitude` 90, `greeting` 85, `model_info` 85, `program_info` 80, `homepage_info` 80, `become_model_info` 40, `registration_steps` 40, `pricing_info` 40) dan `academy_enhanced.json` `keywords` (`technical.id` 65 + `technical.en` 15, `location_info` 40) — BUKAN langsung ke `dataset_prepared.csv`. Variasi gaya (formal/santai/singkatan/dengan-tanpa tanda tanya) dan struktur kalimat asli (bukan template synonym-swap ala EDA lama), dicek satu per satu terhadap checker `is_*_query()` existing untuk hindari overlap intent (mis. `program_info` sengaja hindari kata jadwal/biaya/daftar/cara-jadi-model; `registration_info` hindari "jadi model"; `sensitive_intent` sengaja SERTAKAN kata biaya/fee untuk beda dari `model_info` yang sengaja bebas kata biaya). 2 kalimat diberi catatan risiko ringan saat draft: greeting "hai admin, izin say hi dulu" (revisi dari draft awal "...tertarik gabung" yang overlap `registration_info`) dan homepage_info "academy ini punya cabang lain ga" (sedikit menyerempet `location_info`, dipertahankan atas keputusan user, diverifikasi post-retrain).

**Regenerate + retrain.** `python data_preparation.py` (1068 baris train, augmentasi EDA otomatis — semua 10 kelas sudah di atas target 80 sebelum augmentasi jadi TIDAK ada baris sintetis ditambah untuk sesi ini). Retrain via "Sync & Retrain AI" (dispatch `ProcessChatbotTraining` langsung lewat `artisan tinker`, replikasi persis payload yang dikirim tombol admin — Laravel dev server berjalan tapi kredensial admin login tidak tersedia untuk browser; Flask NLP service dan queue worker `chatbot-training` dinyalakan manual untuk sesi ini). Hasil: akurasi 85.05%, f1_macro 85.11% (dari Flask training response).

**Verifikasi regression suite 94 (isolated before/after, snapshot diambil TEPAT sebelum retrain sebagai baseline, bukan baseline lama):** 92 sama / 2 berubah — 1 rotasi varian jawaban `"jadwal kelas"` (benign, pola tie-break acak yang sudah didokumentasikan sejak Temuan 1), 1 pergeseran nyata `"usia berapa saja model yang terdaftar"` (`model_info` confidence tinggi → `clarification`) akibat kepadatan kata usia/umur baru di 5 kalimat `registration_info`. Dikonfirmasi presisi via `predict_proba` HEAD-pkl vs pkl baru: `location_info` 76.7%→turun untuk `"besok ada kelas ga"` (query tambahan yang diaudit manual, di luar 94-suite) juga bergeser ke `program_info` 54.1% akibat kepadatan kata "kelas" di 80 kalimat baru `program_info`. Semua fix hari ini (Bagian 1 hari-logic, Bug C Tahap A OOD, Temuan 1/2+3+5/6, BUG-8 tema) dan 2 kalimat berisiko-ringan diverifikasi ulang — semua tetap benar.

**Bug ditemukan #1 — `evaluation.py` INTENT_MAP basi.** Angka Run Evaluation awal pasca-retrain terlihat anjlok drastis (akurasi 93.97%→86.04%, presisi 95.16%→79.7%) — investigasi membuktikan ini BUKAN regresi model, melainkan `evaluation.py` menyimpan salinan `INTENT_MAP` terpisah sendiri (sejak commit baseline `574c4a1`, sebelum sesi ini) yang tidak sinkron dengan `data_preparation.py`: hilang `"gratitude"`, `"become_model_info"`, `"photo_upload"` — korpus uji `evaluation.py` yang dibangun ulang sendiri (`load_original()`) diam-diam membuang semua sampel gratitude dan under-count become_model_info di SETIAP evaluasi yang pernah dijalankan. Perbaikan map memicu bug kedua: printer confusion matrix hardcode asumsi 9 kelas (`singkatan = ["C1".."C9"]`) yang crash begitu gratitude kembali jadi kelas ke-10 — diperbaiki jadi dinamis dari `len(labels)`. Dikonfirmasi terisolasi murni ke script pengukuran standalone (dipanggil sebagai subprocess oleh `ProcessChatbotEvaluation`, tidak pernah di-import `app.py`/jalur `/chat` live) — 0 dampak ke perilaku produksi. Evaluasi ulang setelah fix: akurasi 83.21%, presisi 85.98%, recall 82.35%, F1 83.26%, CV 5-fold 85.87%±4.05% (268 sampel uji, 10/10 kelas lengkap, tidak crash). Catatan: perbandingan before/after retrain yang benar-benar adil lewat `evaluation.py` sendiri TIDAK bisa direkonstruksi setelah fakta — `load_original()` selalu membangun ulang dari isi `faq.json`/`academy_enhanced.json` TERKINI (yang sudah berisi 660 kalimat baru), bukan snapshot versi lama; sinyal before/after yang valid untuk retrain ini adalah regression suite 94 (live `app.py`), bukan `evaluation.py`. Commit: `fbb5c93`.

**Bug ditemukan #2 — `_ensure_clarification_candidates()` (Clarification Engine, `nlu_engine.py`) buang kandidat asli yang sudah benar.** Investigasi ask-back untuk 2 query yang bergeser (di atas) membuktikan ranking SEBENARNYA sudah menemukan kandidat yang tepat (`model_info` skor 0.57 untuk query "usia...", `program_info` skor 0.76 untuk "besok ada kelas ga") — tapi karena hasil ranking kurang dari 3 kandidat, seluruh list (termasuk kandidat yang benar) dibuang diganti menu generik statis (`registration_info`/`location_info`/`program_info`) yang TIDAK PERNAH menyertakan `model_info` atau `schedule_info`. Bug pre-existing sejak commit A5 (`0cceb6c`, sebelum sesi ini) — root cause A5 sendiri valid (mencegah query benar-benar tanpa sinyal seperti "Bisa bantu saya?" dapat cuma 1 opsi sempit), tapi implementasinya ("buang semua kalau <3") terlalu luas, ikut membuang kandidat yang justru sudah tepat. Retrain hari ini tidak menyebabkan bug ini — hanya pertama kali membuat 2 query di atas masuk zona confidence ambigu sehingga jalur ini kepakai.

Blast-radius dicek SEBELUM implementasi (bukan sesudah): cuma 1 dari 94 query regression suite yang lewat jalur ini (0 sebelum retrain), dan `resolve_clarification_choice()` (resolver jawaban lanjutan user) generik terhadap panjang list kandidat, tidak ada asumsi tetap-3. **Ini kali PERTAMA sesi ini menyentuh Clarification Engine** (Temuan 2&3 pagi tadi sengaja *tidak* menyentuhnya, fix di `app.py` sebelum NB dipanggil) — izin eksplisit terbatas diberikan user khusus untuk fix ini setelah review rencana lengkap.

Fix: pola *top-up*, bukan buang-total — kandidat asli dipertahankan sebagai opsi utama, slot sisa (sampai `max_candidates`) diisi dari default topik luas, skip duplikat. Kasus benar-benar kosong (ranking gagal total) berperilaku identik seperti sebelumnya (fallback ke default generik, niat A5 tetap utuh). Diverifikasi: `"usia berapa saja model yang terdaftar"` sekarang tampilkan "katalog dan daftar model talent" sebagai opsi 1; `"besok ada kelas ga"` sekarang tampilkan "program dan materi pelatihan" sebagai opsi 1 (sebelumnya keduanya tidak pernah muncul di menu generik lama). Regression suite 94 (isolated before/after fix ini): 91 sama/3 berubah — 2 rotasi varian benign (tidak terkait), 1 adalah fix ini bekerja sesuai rencana. Semua fix NB-dependent hari ini diverifikasi ulang sekali lagi — tetap benar. Commit: `f1f5b96`.

**Limitasi terpisah dicatat, BUKAN diperbaiki sesi ini (backlog):** fix di atas membuat menu ask-back menampilkan kandidat ASLI yang ditemukan ranking — tapi tidak mengubah kandidat apa yang ditemukan ranking itu sendiri. `"besok ada kelas ga"` menampilkan `program_info` (benar sesuai ranking, akibat kepadatan kata "kelas" di kalimat baru `program_info`), BUKAN `schedule_info`/`location_info` — meski kata "besok" secara semantik adalah sinyal waktu/jadwal. `schedule_info` tidak pernah masuk kandidat ranking sama sekali untuk pola kalimat "besok ada kelas ga" — ini pertanyaan terpisah soal tuning `refine_intent()`/kepadatan vocabulary, bukan soal seleksi kandidat clarification. Perlu keputusan/audit tersendiri kalau mau ditutup (opsi: kurangi kepadatan kata "kelas" di kalimat baru `program_info`, atau perbaiki `refine_intent`/`rank_clarification_candidates` agar `schedule_info` ikut dipertimbangkan untuk pola "besok"/"kapan"+"kelas").

**Commit log Tahap 1:** `d5902fb` (training data + retrain), `fbb5c93` (evaluation.py bugfix), `f1f5b96` (clarification engine bugfix).

### Diagnostik + fix akurasi 83.21% (sesi ini) — root cause: `max_features=500` terlalu kecil, BUKAN kurang data

**Diagnostik (murni analisis, sebelum eksekusi apapun):** confusion matrix 10×10 dibangun ulang dari model produksi + `load_original()` (sama persis metodologi `evaluation.py`) untuk investigasi kenapa akurasi 83.21%. Temuan: error TIDAK tersebar merata — terkonsentrasi tajam pada satu pola: `greeting`/`gratitude`/query berbahasa Inggris atau singkatan salah-tembak ke `sensitive_intent` secara spesifik (greeting→sensitive_intent 7x, gratitude→sensitive_intent 6x). Ditelusuri sampai akar: `TfidfVectorizer` produksi di-cap `max_features=500` (`modules/nb_trainer.py:77`, DAN 2 salinan konfigurasi lain — `evaluation.py:311`, `modeling.py:254`), sementara korpus training pasca-Tahap-1 punya 928 kata unik — **46% vocabulary dibuang**, dan yang dibuang cenderung kata langka/informal/asing (bahkan **"makasih" sendiri, kata paling dasar untuk gratitude, tidak masuk 500 kata terpilih**). Dibuktikan mekanismenya: untuk query yang SEMUA katanya di luar 500-kata itu, vektor TF-IDF-nya nol total, `MultinomialNB` jatuh balik ke prior kelas terbesar (`sensitive_intent`, 160 sampel) — simulasi vektor-nol langsung memprediksi `sensitive_intent`, klop persis dengan pola error di confusion matrix.

**Eksperimen kuantifikasi (read-only, 0 file disentuh) sebelum implementasi:** retrain di memori dengan berbagai `max_features` pada data identik — 500→81.3%, 700→82.5%, 928 (tanpa cap)→**85.5%**, di atas 928 plateau (tidak ada gain lagi, membuktikan ini murni masalah pemotongan, bukan "butuh lebih banyak fitur"). Bukti empiris ini yang jadi dasar rekomendasi (b) "perbaiki konfigurasi, bukan tambah data" — disetujui user.

**Koreksi penting sebelum eksekusi:** instruksi awal menyebut `modeling.py:254` sebagai lokasi fix — dicek dulu via grep repo-wide, ternyata `modeling.py` **tidak pernah dipanggil programatik** (cuma direferensikan di 1 baris pesan error, "jalankan modeling.py manual kalau pkl hilang") — bukan jalur training live. Jalur produksi sesungguhnya adalah `modules/nb_trainer.py` (dipanggil `/train/naive-bayes` via Laravel Queue). Ketiga file tetap diperbaiki (`nb_trainer.py` yang kritis, `evaluation.py` sesuai permintaan eksplisit, `modeling.py` untuk konsistensi dokumentasi standalone) — dilaporkan transparan ke user, bukan diam-diam disubstitusi.

**Fix:** `max_features=500` → `1500` di 3 file (`nb_trainer.py:77`, `evaluation.py:311`, `modeling.py:254`+`203` label). Retrain via `ProcessChatbotTraining`.

**Hasil before/after:**

| Metrik | Sebelum (cap 500) | Sesudah (cap 1500) |
|---|---|---|
| Accuracy | 83.21% | **85.45%** |
| Precision | 85.98% | 86.86% |
| Recall | 82.35% | 84.95% |
| F1 | 83.26% | **85.51%** |
| CV 5-fold | 85.87%±4.05% | 88.86%±2.91% |
| gratitude F1 | 85.0% | **95.45%** |
| gratitude→sensitive_intent | 6x | 2x |
| greeting→sensitive_intent | 7x | 5x |
| become_model_info→homepage_info | 5x | 4x |

**Verifikasi:** regression suite 94 (isolated before/after): **93 sama/1 berubah — perubahan itu sendiri adalah PERBAIKAN** (`"usia berapa saja model yang terdaftar"`, yang tadinya jatuh ke ask-back ambigu karena kepadatan kata "usia" baru, sekarang kembali confident `model_info` langsung, tanpa perlu klarifikasi). Semua fix NB-dependent hari ini (Bagian 1, Bug C Tahap A, Temuan 1/2+3+5/6, BUG-8, 2 kalimat berisiko) diverifikasi ulang — tetap benar.

**Verifikasi khusus 5 contoh OOV yang jadi bukti diagnostik awal (live `/chat` end-to-end, bukan cuma `predict()` mentah):**
- `"thank you so much"` → **gratitude (BENAR, fixed penuh)**
- `"mksh"` → **gratitude (BENAR, fixed penuh)**
- `"wassup"` → `clarification` (BUKAN lagi confidently-salah `sensitive_intent`, tapi juga belum confidently-benar `greeting` — improvement nyata di UX meski belum 100% resolved)
- `"haaii"` → `clarification` (pola sama seperti wassup)
- `"trims"` → `clarification` (pola sama seperti wassup)

**2 akar masalah TAMBAHAN ditemukan saat verifikasi 3 kata yang belum fully-resolved (DILAPORKAN, TIDAK diperbaiki — di luar scope yang disetujui user untuk sesi ini):**

1. **`data_preparation.py` punya split 80/20 internal yang HASIL 20%-nya dibuang, tidak pernah dipakai/disimpan di mana pun.** `dataset_prepared.csv` dibangun dari `X_train_text` (80% dari raw corpus, HASIL `train_test_split(..., random_state=337, stratify=y)` di `data_preparation.py` sendiri) — 20% sisanya cuma dipakai untuk print demo lalu dibuang. Dibuktikan: `"wassup"`, `"hoi"`, `"yo"`, `"haaii"` ADA di `faq.json` (bagian greeting original, bukan tambahan Tahap 1) tapi **TIDAK ADA SAMA SEKALI** di `dataset_prepared.csv` — kebetulan jatuh ke potongan 20% yang dibuang tadi. Ini artinya `max_features` berapa pun tidak akan pernah menolong kata-kata ini, karena mereka tidak pernah sampai ke tahap vectorizer sama sekali.
2. **Train/inference mismatch untuk singkatan gratitude.** `SLANG_MAP` di `data_preparation.py` (baris 51-53) menyatukan `"thx"/"thanks"/"trims"/"tq"/"mksh"/"nuhun"/"suwun"` semua jadi SATU token kanonis `"terima kasih"` SEBELUM training — jadi model tidak pernah belajar token "trims"/"tq"/"mksh" sebagai token tersendiri, hanya "terima kasih". Tapi `app.py`'s `normalize_informal()` (live, dipanggil sebelum NB) pakai `INFORMAL_WORD_MAP` yang BERBEDA dan TIDAK memuat kata-kata gratitude slang ini sama sekali — jadi saat user live mengetik "trims", kata itu dikirim APA ADANYA ke vectorizer yang tidak pernah melihat token itu.

**Catatan `become_model_info↔homepage_info` (5x→4x, TIDAK diminta perbaiki sesi ini):** contoh error (`"keuntungan academy"`, `"kelebihan academy"`, `"why choose academy"`) menunjukkan pola genuine semantic overlap (bukan OOV — kata-kata ini SEKARANG masuk vocab, tapi tetap salah) — sesuai dugaan awal sebelum fix, ini kemungkinan butuh penambahan keyword/data spesifik `become_model_info` di iterasi kedua, bukan masalah vocabulary cap. **Menunggu keputusan user untuk iterasi kedua**, TIDAK ditindaklanjuti sesi ini.

**Commit:** `b5d7389`.

### Fix mekanisme: unifikasi normalisasi train/live + hapus split 80/20 yang buang data (sesi ini)

Target user: akurasi/precision/recall 90%+, LANGSUNG EKSEKUSI (tanpa approval bertahap), murni perbaikan MEKANISME (tidak menambah/mengubah kalimat training).

**Fix 1 — `modules/informal_word_map.py` (baru): SATU sumber normalisasi ejaan informal, dipakai BERSAMA training dan live.** Mirip pola `SCHEDULE_CONTEXT_KEYWORDS` (`nlu_engine.py`) yang sudah dipakai hari ini. Sebelumnya `app.py`'s `INFORMAL_WORD_MAP` (live, sempit — murni ejaan) dan `data_preparation.py`'s `SLANG_MAP` (training, lebih luas — ejaan + collapsing sinonim lintas-topik dicampur jadi satu) dikelola terpisah, menyebabkan kata seperti `"trims"`/`"tq"`/`"mksh"` dicollapse ke `"terima kasih"` SAAT training tapi TIDAK saat live — model tidak pernah belajar token aslinya. Collapsing sinonim lintas-topik (`"alamat"`→`"lokasi"`, `"gabung"`→`"daftar"`, dst) SENGAJA TETAP training-only (`CONTENT_SYNONYM_MAP` terpisah di `data_preparation.py`) — banyak checker `is_*_query()` bergantung pada kata asli itu sebagai keyword sendiri, unifikasi itu butuh audit dampak tersendiri di luar scope. `"buat"`/`"bwt"` tetap dikecualikan dari map bersama sesuai alasan yang sudah terdokumentasi di `app.py` (ambigu "untuk" vs "membuat"). Merge diverifikasi sebagai strict superset dari `SLANG_MAP` lama: 0 dihapus, 0 berubah, 6 ditambah (dari sisi `app.py`, mis. `"aja"`→`"saja"`).

**Fix 2 — `data_preparation.py`: hapus split 80/20 internal yang 20%-nya dibuang permanen, tidak pernah dipakai.** Dibuktikan `X_test_text` hasil split lama HANYA dipakai untuk 1 baris print (`"Data uji (murni): N baris"`), nilainya sendiri tidak pernah disimpan/dibaca oleh `nb_trainer.py` maupun `evaluation.py` (keduanya split ulang secara independen dari sumber asli). Dikonfirmasi konkret: `"wassup"`/`"hoi"`/`"yo"`/`"haaii"` ada di `faq.json` (greeting original) tapi 100% absen dari `dataset_prepared.csv` — independen dari `max_features` berapa pun. Diperbaiki: pakai 100% data (1336 baris) untuk augmentasi/training.

**Hasil setelah regenerate `dataset_prepared.csv` (1336 baris, 100% data asli) + retrain:** accuracy 85.45%→86.57%, F1 85.51%→86.57%, gratitude F1 95.45%→**100%**. `"trims"` sekarang benar diklasifikasi gratitude secara live (sebelumnya rusak akibat OOV). Regression suite 94 (isolated before/after): **91 sama/3 berubah, semua benign** (2 rotasi varian jawaban, 1 perbaikan routing — `"byaya"` sekarang ternormalisasi live sama seperti training, source berubah dari `rapidfuzz_matching` ke `static_dictionary`, konten jawaban tetap sejalan). Semua fix NB-dependent hari ini diverifikasi ulang — tetap benar.

**Bug integritas evaluasi ditemukan SENDIRI dan diperbaiki (bukan dilaporkan lalu didiamkan) saat mengejar target 90%.** `nb_trainer.py` punya split 80/20 internal SENDIRI dari `dataset_prepared.csv`, dipakai untuk fit model FINAL yang disimpan (model tidak pernah lihat 20% miliknya sendiri). Karena `data_preparation.py` (Fix 2 di atas) sekarang tidak lagi membuang apa pun, populasi datanya nyaris SAMA PERSIS dengan populasi `evaluation.py`'s `load_original()`. Percobaan memperkecil holdout `nb_trainer.py` ke 5% (95/5) sempat dicoba — Run Evaluation melonjak ke headline **95.15%** — tapi verifikasi langsung (cek baris demi baris) membuktikan **67.9% baris "test" `evaluation.py` TERNYATA JUGA ada di training set `nb_trainer.py`** — bukan generalisasi asli, itu data leakage. Dikembalikan ke `test_size=0.2` (nilai asli) supaya overlap sedekat mungkin ke fraksi holdout `evaluation.py` sendiri (20%) — diverifikasi: overlap turun dari 67.9% ke **10.4%**, akurasi jujur (subset baris yang genuinely tidak overlap) **~85.4%**, konsisten dengan angka 86.57% yang dilaporkan (bukan 95%). Dicatat sebagai limitasi arsitektur yang butuh koordinasi split antar-script untuk benar-benar tuntas — di luar scope perbaikan mekanisme same-day ini.

**Status jujur terhadap target 90%+ (TIDAK tercapai secara bersih):** accuracy dilaporkan 86.57%, CV 5-fold 89.14%±2.15%, akurasi jujur (leakage-checked) ~85.4%. `"wassup"`/`"hoi"`/`"yo"`/`"haaii"` MASIH belum sampai ke model yang di-deploy — dikonfirmasi SEKARANG ADA di `dataset_prepared.csv` (Fix 2 berhasil), tapi kelima kata ini konsisten jatuh ke 20% test partition `nb_trainer.py` sendiri akibat `random_state=337` yang sama dipakai di mana-mana (satu lapis lebih dalam dari yang disentuh Fix 2). Perilaku live end-to-end untuk kata-kata ini tetap membaik (dari confidently-salah → ask-back ambigu, diverifikasi), dan `"trims"`/`"mksh"` sudah sepenuhnya benar. `become_model_info↔homepage_info` di confusion matrix NB terisolasi TIDAK berubah, tapi beberapa contoh konkret (`"keuntungan academy"`, `"kelebihan academy"`) sekarang **resolve benar end-to-end** lewat layer pipeline SEBELUM NB (`academy_knowledge`, `database_realtime`) — metrik NB-saja meremehkan perilaku live sesungguhnya untuk pasangan ini.

**Rekomendasi paling efisien untuk benar-benar mencapai 90%+ (belum dieksekusi, menunggu keputusan user):**
1. **Paling murah/cepat:** ganti `random_state` di `nb_trainer.py` (mis. dari `337` ke seed lain) ATAU pakai stratified split yang tidak selalu menyisihkan baris kelas kecil yang sama — akan langsung memasukkan `"wassup"` dkk ke training pada retrain berikutnya, tanpa menyentuh rasio split sama sekali.
2. **Lebih rigorus tapi lebih banyak kerja:** koordinasikan split antar `data_preparation.py`/`nb_trainer.py`/`evaluation.py` supaya benar-benar tidak ada overlap (mis. `data_preparation.py` menentukan SATU split resmi dan menyimpan kedua bagian sebagai file terpisah, `nb_trainer.py` melatih dari bagian "train" itu langsung tanpa split ulang, `evaluation.py` mengevaluasi dari bagian "test" yang SAMA) — menghilangkan leakage measurement sepenuhnya, bukan cuma meminimalkan.
3. **`become_model_info↔homepage_info`:** TIDAK direkomendasikan tambah data dulu (sesuai instruksi eksplisit) — cek dulu apakah opsi 1/2 di atas ikut memperbaiki confusion matrix NB-nya sebelum memutuskan perlu data tambahan atau tidak.

**Commit:** `e79a4f7`.

### Investigasi `random_state` `nb_trainer.py` (sesi ini) — DITUTUP, TIDAK diterapkan, rekomendasi #1 di atas TERBUKTI SALAH

Rekomendasi #1 di atas ("ganti `random_state`, paling murah") diinvestigasi sesuai instruksi user, dengan syarat wajib: ulangi pengecekan overlap row-by-row SETELAH ganti seed, batalkan kalau overlap melebar mendekati insiden 67.9% sebelumnya.

**Metodologi pengecekan leakage (dipakai konsisten di seluruh investigasi hari ini, dicatat eksplisit untuk siapa pun yang mengulang di kemudian hari):**
1. Bangun ulang `X_test_eval` = 20% hasil `train_test_split(X_text, y, test_size=0.2, random_state=337, stratify=y)` pada `df_ori` dari `load_original()` (persis logika `evaluation.py`, TIDAK diubah — ini "kebenaran" test set yang mau diaudit).
2. Bangun `X_train_nb` = bagian train hasil `train_test_split` PADA `dataset_prepared.csv` dengan `random_state`/`test_size` yang sedang diuji (persis logika `nb_trainer.py`).
3. Hitung overlap: `sum(1 for t in X_test_eval if t in set(X_train_nb))`, laporkan sebagai jumlah DAN persentase dari `len(X_test_eval)`.
4. (Opsional, untuk kuantifikasi dampak riil) Filter `X_test_eval` ke baris yang TERBUKTI tidak overlap saja, jalankan model produksi ke subset itu, bandingkan akurasinya dengan angka yang dilaporkan "Run Evaluation" — gap besar = indikasi kuat leakage mempengaruhi angka yang dilaporkan.

**Hasil pencarian seed:** diuji 90 seed berbeda (0-59 berurutan + 30 seed acak sampai 100.000) dengan `test_size=0.2` tetap. **SEMUA 90 seed menunjukkan overlap 67-75%** terhadap test set `evaluation.py` — HANYA `random_state=337` (nilai yang sudah dipakai) yang menunjukkan overlap rendah (10.4%). Tidak ada satu pun seed alternatif yang aman dipakai.

**Root cause kenapa 337 "istimewa" (dan kenapa itu BUKAN alasan bagus untuk bergantung padanya):** `337` dipakai IDENTIK di ketiga script (`data_preparation.py`, `nb_trainer.py`, `evaluation.py`) yang membaca sumber data yang SAMA PERSIS dalam URUTAN BARIS yang sama. `train_test_split` dengan seed yang SAMA pada dua array yang panjang/urutannya nyaris identik menghasilkan pemilihan INDEKS yang nyaris identik pula — jadi "train" di `nb_trainer.py` dan "train" di split internal `evaluation.py` cenderung memilih baris yang SAMA, yang secara TIDAK SENGAJA meminimalkan overlap antara "test" `evaluation.py` dan "train" `nb_trainer.py`. ***Ini kebetulan structural dari pemakaian seed yang sama di tiga tempat, BUKAN properti "quality split" yang sengaja dirancang*** — begitu seed diganti (untuk tujuan APAPUN, termasuk supaya `"wassup"` masuk training), keselarasan indeks ini hilang, dan overlap langsung melonjak ke baseline "acak" ~70-75% yang sesuai perhitungan populasi (dua subset acak independen dari populasi yang nyaris sama akan overlap sebesar kira-kira fraksi ukuran train-nya, ≈80%).

**Keputusan: TIDAK mengganti `random_state`.** Rekomendasi #1 sebelumnya TERBUKTI SALAH setelah benar-benar diuji (bukan cuma diasumsikan) — mengganti seed memang akan memasukkan `"wassup"`/`"hoi"`/`"yo"`/`"haaii"` ke training, tapi dengan ongkos merusak validitas SEMUA angka "Run Evaluation" ke depannya (leakage 67-75%, bukan cuma untuk retrain ini). `nb_trainer.py` dibiarkan TIDAK berubah (`random_state=337`, `test_size=0.2`, sama seperti commit `e79a4f7`). `"wassup"`/`"hoi"`/`"yo"`/`"haaii"` TETAP belum sampai ke model yang di-deploy — status tidak berubah dari sebelumnya, TIDAK ada file yang diubah/di-commit untuk investigasi ini (murni diagnostik, dikonfirmasi via `git status` bersih setelahnya).

**Rekomendasi TERBARU (menggantikan rekomendasi #1 yang gugur):** satu-satunya jalan yang benar-benar aman adalah rekomendasi #2 di atas (koordinasikan split antar 3 script secara eksplisit, bukan 3 split independen yang kebetulan "selaras" lewat seed yang sama) — TIDAK ada shortcut murah yang valid. Menunggu keputusan user apakah ini sepadan dikerjakan (perubahan arsitektur, bukan 1 baris), atau status `"wassup"` dkk diterima sebagai known limitation permanen.

### AUDIT + FIX — 4 Temuan baru dari testing manual (sesi ini)

**Temuan 4 — `"makasih"` (dan SEMUA variasi gratitude) dapat fallback "belum tersedia di knowledge base" — AUDIT + FIX LANGSUNG (izin eksplisit user).** Root cause: `academy_enhanced.json`'s `responses` (dan `keywords`) TIDAK PERNAH punya entri `"gratitude"` — pola SAMA PERSIS dengan bug `evaluation.py` stale `INTENT_MAP` yang diperbaiki lebih awal hari ini, di file berbeda. `"greeting"` selalu punya entri di sana; `"gratitude"` tidak pernah. Dikonfirmasi: NB benar memprediksi `intent="gratitude"`, tapi `select_knowledge_answer(query, "gratitude", NLU_SSOT_DATA, allow_general_fallback=False)` return `''` (tidak ada yang bisa dicari) — `build_dynamic_response()` jatuh ke fallback generik, PADAHAL `get_ssot_intent_answers("gratitude")` (jalur terpisah, sumber `faq.json`) membuktikan konten gratitude yang valid MEMANG ADA. Bug ini mempengaruhi SEMUA frasa gratitude, bukan cuma kata `"makasih"` — dikonfirmasi bukan proses Flask stale (proses fresh, semua file terkonfirmasi current). Fix: tambah entri `"gratitude"` ke `responses` (id+en), meniru struktur `"greeting"` persis, reuse teks yang SUDAH dipakai di tempat lain (bukan konten baru). Diverifikasi: `"makasih"`, `"makasih ya"`, `"terima kasih"`, `"makasih banyak"`, `"thanks"`, `"trims"`, `"mksh"`, `"thank you"` semua sekarang dapat balasan gratitude asli. Regression suite 94 (isolated before/after): 91 sama/3 berubah, semua benign (rotasi wrapper text, intent+source sama di kedua sisi). Commit: `331c11d`.

**Temuan 1 — `"saya mau gabung akademi ini, bagaimana caranya?"` nyasar ke clarification generik — FIXED, commit `d330e90`.** `is_registration_steps_query()` (`app.py:2184`) punya keyword `"mau join"`, `"cara gabung"`, `"gabung academy"`, `"cara bergabung"`, `"ingin bergabung"` — TAPI TIDAK ADA yang cocok dengan pola kalimat ini secara persis: query punya struktur "[mau] gabung [objek], [bagaimana] caranya" (kata "cara"/"caranya" muncul di KLAUSA TERPISAH di akhir kalimat, bukan frasa "cara gabung" yang berdekatan), PLUS kata `"akademi"` (ejaan Indonesia) sementara keyword `"gabung academy"`/`"join academy"` cuma mengenali ejaan Inggris `"academy"`. Dikonfirmasi EMPIRIS: `is_registration_steps_query()` return `False` untuk kalimat asli → jatuh ke NB → `clarification` (menu 3 opsi, salah satunya "proses dan langkah pendaftaran" MEMANG relevan tapi disajikan sebagai menu ambigu, bukan jawaban langsung). **Diuji 2 variasi user: KEDUANYA sudah match dengan benar** (`"mau join akademi ini gimana"` → cocok keyword `"mau join"`; `"cara gabung di sini gimana"` → cocok keyword `"cara gabung"`) — jadi ini **gap SEMPIT/tunggal, bukan pola luas**, spesifik ke struktur "mau/pengen/ingin gabung + [objek] + [cara-question terpisah di akhir]".
**Fix diterapkan:** tambah keyword `"mau gabung"` dan `"ingin gabung"` ke `is_registration_steps_query()` (`"ingin gabung"` otomatis menangkap juga "pengen gabung" karena `INFORMAL_WORD_MAP` sudah memetakan `"pengen"`→`"ingin"`) — 2 kata kunci baru, pola sama seperti `"mau join"`/`"saya mau daftar"` yang sudah ada. Diverifikasi: ketiga kalimat uji (asli + 2 variasi) sekarang match `registration_steps` dengan benar.

**Temuan 2 — `"apakah ada kelas di jam 10.00?"` dijawab LOKASI (92% confidence) — FIXED, commit `4d44906`.** Root cause: `location_info` adalah kelas GABUNGAN (`INTENT_MAP`: `"schedule_info": "location_info"`) — NB SAH belajar bahwa kalimat berisi "jam"+angka jam termasuk kelas gabungan ini (bukan salah-klasifikasi kelas,by design arsitektur 10-kelas). Masalah SEBENARNYA ada di lapis SETELAHNYA: pemilihan jawaban di dalam kelas gabungan ini jatuh ke varian LOKASI (bukan JADWAL), karena tidak ada logic yang membandingkan jam yang disebut terhadap rentang jam kelas asli (11.00–15.00). Diuji EMPIRIS ke `predict_proba`: `"jam 11 ada kelas tidak"` → `location_info` 98.98%, `"apakah ada kelas di jam 10.00?"` → `location_info` 92.30% — genuinely confident NB, bukan rule-based salah-match.
**Ditemukan bonus:** `ENTITY_PATTERNS["jam"]` (`nlu_engine.py:127-128`) SUDAH ADA tapi cuma tangkap format bertitik/kolon (`"10.00"`/`"16.00"`) — TIDAK menangkap jam polos tanpa menit (`"jam 11"`, `"jam 2 siang"`). Dan meski entity berhasil diekstrak, `apply_reasoning()` (`nlu_engine.py:811-852`) SAAT INI cuma mengecek `entities["umur"]` dan `entities["hari"]` — TIDAK PERNAH memakai `entities["jam"]` sama sekali (diekstrak tapi tidak dipakai).
**Diuji 4 variasi jam:** `"kelas jam berapa aja"` (tanpa angka spesifik) → SUDAH BENAR (`schedule_info` via `academy_knowledge`, tidak perlu fix). `"ada kelas jam 2 siang ga"` (14:00, DALAM rentang 11-15) dan `"jam 11 ada kelas ga"` (11:00, DALAM rentang) → SEHARUSNYA jawaban konfirmasi positif setelah fix, BUKAN fallback. `"jam 16.00 ada kelas ga"` (16:00, LUAR rentang) → SEHARUSNYA fallback setelah fix.
**Fix diterapkan (skala mirip Bagian 1 pagi tadi):**
1. Perluas `ENTITY_PATTERNS["jam"]` (`nlu_engine.py:127-128`) — sekarang mensyaratkan literal `"jam"` sebagai prefix (aman dari false-positive umur/harga), tangkap jam polos (`"jam 11"`) maupun bertitik/kolon (`"jam 10.00"`), opsional diikuti `pagi`/`siang`/`sore`/`malam`.
2. Tambah boosting `"jam"` di `refine_intent()` (`nlu_engine.py`, setelah blok boosting `"hari"`) — pola SAMA PERSIS seperti boosting `"hari"`, disyaratkan `_has_schedule_context()` juga → boost ke `schedule_info`.
3. Tambah cabang baru di `apply_reasoning()` (`nlu_engine.py`, setelah cabang `"hari"`, plus helper baru `_extract_jam_hour()` yang reuse `ENTITY_PATTERNS["jam"]` langsung — bukan lewat `entities` dict generik, karena disambiguasi jam/menit/pagi-siang-sore-malam butuh akses group by posisi) — ekstrak jam (dengan normalisasi 12→24 jam: `siang`/`sore`/`malam` + jam<12 → +12), bandingkan ke rentang `CLASS_START_HOUR=11`–`CLASS_END_HOUR=15`:
   - Dalam rentang → jawaban konfirmasi positif (mirip pola "match" hari kemarin).
   - Luar rentang → **KEPUTUSAN USER: fallback MINIMAL** `"Silakan hubungi admin Academy Next Top Model untuk informasi lebih lanjut."` — SENGAJA TIDAK menyebut jadwal alternatif/detail.

**Diverifikasi lengkap:** `"apakah ada kelas di jam 10.00?"` (10:00, luar rentang) → fallback ✓. `"ada kelas jam 12 ga?"` (12:00, dalam rentang) → konfirmasi positif ✓. `"jam 16.00 ada kelas ga"` (16:00, luar rentang) → fallback ✓. `"jam 11 ada kelas ga"` (11:00, batas bawah rentang) → konfirmasi positif ✓. `"ada kelas jam 2 siang ga"` (dinormalisasi ke 14:00, dalam rentang) → konfirmasi positif ✓. **Verifikasi negatif:** `"kelas jam berapa aja"` (tanpa jam spesifik) → TIDAK terpengaruh, tetap jawaban generik `academy_knowledge` seperti sebelumnya ✓.

**Verifikasi gabungan (Temuan 1+2, satu regression run):** regression suite 94 query, isolated before/after: 92 sama/2 berubah — keduanya rotasi wrapper text benign (intent+source identik di kedua sisi), tidak terkait fix ini.

**Temuan 3 — `"Apakah ANTM bisa membantu saya jadi model profesional?"` vs `"Gimana caranya jadi model profesional?"` — FIXED, commit `1acfd23`.** Mekanisme `variant_filter_keywords` (fix Grup C lama) DIKONFIRMASI MASIH ADA DAN UTUH, TIDAK terhapus — field `can_help_confirmation` (`academy_enhanced.json`, knowledge_fields.become_model_info) tetap ada dengan `strict_keywords: true` dan keyword `"apakah bisa membantu"`/`"bisakah membantu"`/dst. Root cause SEBENARNYA: keyword itu mensyaratkan FRASA BERDEKATAN PERSIS "apakah bisa membantu" — TAPI kalimat asli `"Apakah ANTM bisa membantu..."` menyisipkan kata "ANTM" di antara "apakah" dan "bisa membantu", MEMUTUS keberdekatan frasa. Dikonfirmasi via `_score_field()` langsung: field `can_help_confirmation` skor **0.0000** untuk kalimat ini (seharusnya match, tidak match) — SAMA seperti kalimat `"Gimana caranya..."`, keduanya jatuh ke field `"full"` generik (skor 0.1150 identik). **Ini BUKAN bug yang sama dengan `become_model_info↔homepage_info` confusion matrix (item #35)** — itu soal NB salah pilih INTENT top-level; ini soal field/variant SELECTION di DALAM intent `become_model_info` yang sudah benar. Catatan: pengujian LANGSUNG hari itu kebetulan menghasilkan 2 balasan yang BERBEDA teks (bukan identik persis seperti laporan awal user) — karena `select_best_variant()` (lexical similarity, ada elemen tie-break acak) kebetulan membedakan keduanya kali itu; TAPI root cause (kedua kalimat salah masuk field yang SAMA, `"full"`, alih-alih `can_help_confirmation` untuk kalimat pertama) TETAP valid dan berpotensi menghasilkan jawaban yang sama/nyaris sama di kesempatan lain (bergantung hasil tie-break) — konsisten dengan pengamatan awal user.

**Rencana (regex toleran) disetujui user, dipilih atas alternatif "tambah keyword eksplisit satu-satu"** supaya field tahan terhadap sisipan kata APAPUN, bukan cuma tambal 1 variasi yang baru ditemukan.

**Fix diterapkan:**
1. `_score_field()` (`modules/knowledge_retriever.py`) — tambah dukungan `keyword_regex` (list regex, opt-in, default kosong = 0 dampak ke field lain yang tidak mendefinisikannya). Regex yang match dihitung sebagai hit dengan bobot sama seperti keyword literal (0.15).
2. Field `can_help_confirmation` (`academy_enhanced.json`) — tambah `keyword_regex`, 3 pola (`apakah`/`apa`/`bisakah` + 0-3 kata sisipan + `bisa membantu`/`bisa bantu`/`membantu`/`bantu`). Dibatasi 0-3 kata (bukan tak terbatas) supaya presisi — mentolerir sisipan nama brand/frasa pendek ("ANTM", "academy ini", "kalian") tapi tidak menembus kalimat panjang tak-terkait yang kebetulan menyebut "apakah" dan "bisa membantu" jauh terpisah.

**Diverifikasi lengkap (live pipeline + `_score_field()` langsung):**
- `"Apakah ANTM bisa membantu saya jadi model profesional?"` (1 kata sisipan) → varian singkat konfirmasi ✓, skor `_score_field()` 0.2250.
- `"apakah academy ini bisa membantu saya jadi model profesional?"` (2 kata sisipan) → varian singkat ✓, skor 0.2250.
- `"bisakah kalian membantu saya jadi model"` (pola `bisakah`) → skor 0.2250 ✓.
- `"apakah teman saya yang tinggal jauh dari sini bisa membantu saya untuk jadi model profesional"` (7 kata sisipan, **melebihi batas 0-3**) → jatuh ke varian panjang generik ✓, skor **0.0000** — membuktikan batasan bekerja by design, bukan kebetulan lolos 2 contoh yang ditemukan.
- **Verifikasi negatif:** `"gimana caranya jadi model profesional?"` → TETAP varian panjang (tidak ikut berubah) ✓, skor 0.0000 (tidak ada "apakah"/"bisakah" sama sekali, field lain yang menang).

**Verifikasi gabungan (Temuan 1+2+3, satu regression run terakhir):** regression suite 94 query, isolated before/after (baseline sebelum Temuan 1): **92 sama/2 berubah** — keduanya rotasi wrapper text benign (intent+source identik di kedua sisi), tidak terkait ketiga fix ini.

### TAHAP 2 (sesi ini) — Perluasan besar `OUT_OF_DOMAIN_KEYWORDS`: 13 → 618, commit `99684c3`

**Latar belakang:** blacklist lama (13 kata, mayoritas profesi) terbukti punya celah nyata (user menemukan "bengkel" lolos, tidak terdaftar) — bersifat reaktif (baru ditambah begitu ada laporan konkret, pola yang sudah didokumentasikan sejak Temuan 3/Bug C Tahap A/Tahap B). User minta perluasan proaktif ~700 kata/frasa, dikerjakan 3 langkah terpisah dengan approval di tiap langkah.

**Prasyarat WAJIB (dikerjakan & diverifikasi TERPISAH sebelum kata baru ditambah):** `is_out_of_domain_query()` sebelumnya pakai substring polos (`k in normalized`) — bug class yang SAMA dengan insiden lama "remaja" mengandung "aja"/"harga" mengandung "ga", cuma belum pernah kena karena listnya pendek. Diganti jadi 1 regex word-boundary gabungan yang di-precompute sekali saat modul load (`_OUT_OF_DOMAIN_PATTERN`, pola sama seperti `_THEME_PHRASE_PRIORITY` BUG-8 dan `SCHEDULE_CONTEXT_KEYWORDS` Bagian 1) — 1 scan per request, bukan loop per-keyword (lebih cepat juga). **Diverifikasi TERISOLASI sebelum kata baru ditambahkan:** 13 kata lama + pola matematika semua tetap terdeteksi benar; regression suite 94 isolated: 93/94 sama, 1 rotasi wrapper benign.

**Langkah 1 — draft kategori:** ~700 kandidat disusun 4 kategori (profesi/pekerjaan, tempat/bisnis/usaha, topik umum di luar academy, kategori lain relevan), direview user di level kategori. 4 pengecualian disetujui:
1. Profesi entertainment/modeling-adjacent (fotografer, penjahit, desainer, aktor/aktris, sutradara, dll) — terlalu dekat domain academy sendiri.
2. `"sekolah"` bare — academy sendiri berkonteks "sekolah model"; jenjang spesifik (sd/smp/sma/universitas/kampus/tk/paud/bimbel/tempat les) tetap masuk.
3. Salon/beauty/gym/kesehatan-diet dll — TIDAK diputuskan di muka, dicek satu-per-satu di Langkah 2.
4. `"mall"` bare — academy berlokasi di dalam mall (TSM Cibubur), risiko terlalu tinggi.

**Langkah 2 — cek tabrakan (613 kandidat final setelah 4 pengecualian):** setiap kata dicek word-boundary terhadap 4 sumber: (A) kosakata academy legitimate — 3.627 string dari semua `questions`/`answers` `faq.json`, semua nested string `academy_enhanced.json` (`keywords`/`responses`/`retrieval`), semua keyword literal di dalam SETIAP fungsi `is_*_query()`, semua key `EXACT_QA`, 1336 kalimat `dataset_prepared.csv`; (B) 94 query regression suite; (C) 98 keyword + 34 teks respons dari 33 tema BUG-8; (D) 32 string kategori/kota/nama model dari database live (MySQL dicek langsung). **Hasil: 605 lolos / 8 gagal.** 0 tabrakan dengan regression suite maupun database model di seluruh 613 kandidat — 8 kegagalan semuanya dari kosakata academy atau tema BUG-8:

| Kata dibuang | Sumber tabrakan |
|---|---|
| `kontrak kerja` | faq.json `pricing_info` ("kontrak kerja sama dengan model") |
| `gym` | tema `sportwear_premium` ("gym wear") |
| `bandara` | `academy_enhanced.json` location_info ("dari bandara jauh ga ke lokasi academy") |
| `renang` | tema `swimwear` ("baju renang") |
| `laptop` | `academy_enhanced.json` technical_support ("hp dan laptop tapi tidak bisa login") |
| `pantai` | tema `sea_beach` |
| `wisuda` | tema `graduation` |
| `atletik` | tema `sporty` |

Item ⚠️ yang sempat diragukan di Langkah 1 (salon, salon kecantikan, barbershop, spa, klinik kecantikan, tempat pijat, tempat refleksi, diet sehat, mental health, toko baju, toko sepatu, desain interior, studio musik, studio rekaman, instruktur mengemudi, percetakan, toko fotokopi) — **SEMUA LOLOS** kecuali `gym` (sudah masuk tabel di atas).

**Langkah 3 — implementasi:** 605 kata ditambahkan ke `OUT_OF_DOMAIN_KEYWORDS` (13 lama + 605 baru = **618 total**), dikelompokkan 4 kategori dengan komentar penjelas di kode.

**Verifikasi lengkap setelah 618 kata live:**
- **30 sampel acak** (8+8+8+6 dari 4 kategori), diuji dalam kalimat OOD wajar ("berapa biaya X"/"dimana lokasi X") lewat pipeline `/chat` penuh: **30/30 tertolak benar** via `out_of_domain_detector`.
- Regression suite 94 (isolated before/after, state 618-kata penuh): **92 sama/2 berubah**, keduanya rotasi wrapper benign, 0 regresi.
- Temuan 4 (kontak/kapan) tetap benar; 2 kasus historis yang memang belum tertutup ("berapa jumlah planet di tata surya?", "apa ibukota jepang?") status TIDAK berubah (bukan regresi baru, memang belum pernah tertutup sejak Bug C Tahap A).
- **Semua 33 tema BUG-8 diuji end-to-end** (1 query per tema): 33/33 tetap dapat `model_recommendation`/`database_realtime`, 0 salah tertolak — pengecekan statis Langkah 2 terbukti valid saat live.
- **Kalimat campuran** (kata OOD + konteks academy/modeling eksplisit dalam kalimat sama) diuji 7 kasus, dilaporkan apa adanya:
  - 5/7 perilaku blacklist wajar (salon, toko baju, mental health, studio musik → tertolak benar; "gym" tidak lagi trigger apa pun karena sudah dibuang di Langkah 2, jadi pertanyaan fasilitas gym tetap terjawab normal).
  - 1/7 **bug pre-existing TIDAK TERKAIT Tahap 2**: `"apakah model di sini perlu diet sehat"` dibajak layer pencarian-nama-model SEBELUM sempat sampai ke OOD check — dikonfirmasi lewat tes kontrol tanpa kata baru sama sekali (`"model di sini"` selalu kena pola ini, independen dari kata OOD apa pun) — dicatat, tidak diperbaiki (di luar scope).
  - 1/7 **edge case false-positive genuine, ditemukan & dilaporkan (BUKAN diam-diam diterima)**: `"apakah pelatihnya lulusan universitas modeling"` tertolak OOD — `"universitas"` (dipertahankan sesuai keputusan jenjang pendidikan) salah tangkap pertanyaan legitimate soal kualifikasi pelatih academy. TIDAK diperbaiki sesi ini — trade-off yang melekat pada pendekatan blacklist (bukan pemahaman semantik), dicatat sebagai backlog untuk keputusan lanjutan.
  - **Temuan tambahan (pre-existing, dikonfirmasi via tes kontrol terpisah, TIDAK terkait Tahap 2):** pola `"cara daftar jadi X"` dibajak `rapidfuzz_matching` SEBELUM sempat sampai `is_out_of_domain_query()`, untuk X apa pun termasuk kata OOD yang SUDAH lama ada (`dokter`, `guru`, `pilot`) — bukan sesuatu yang baru muncul dari 605 kata Tahap 2.

**Known limitation (sama seperti pola Bug C Tahap A/Tahap B — dicatat eksplisit, bukan kegagalan baru):** `OUT_OF_DOMAIN_KEYWORDS` TETAP blacklist murni, BUKAN pemahaman semantik. 618 kata mencakup jauh lebih luas dari 13 kata lama, tapi kata/topik di LUAR daftar ini masih berpotensi lolos sampai ada laporan/temuan konkret — pola yang sama persis dengan filosofi "reaktif, bukan exhaustive" yang sudah ditetapkan sejak Temuan 3.

### AUDIT GABUNGAN — Backlog #32/#37/#38 + Scan Tambahan (sesi ini, sebelum hosting)

Final cleanup sebelum hosting: audit + fix 4 item (root cause + rencana ditunjukkan dulu, dieksekusi setelah approval, urutan #37 → #38 → #32 → Scan tambahan sesuai analisis interaksi).

**#37 — False-positive jenjang pendidikan, FIXED, commit `28f856f`.** Investigasi lebih dalam (bukan cuma 1 contoh awal "universitas"): academy menerima usia 4-25 tahun (rentang lebar anak-anak s/d dewasa muda) — dibuktikan lewat 6 kalimat REALISTIS (`"saya masih kuliah di universitas, bisa daftar academy ini juga ga"`, `"anak saya masih tk, ada kelas ga buat usia segitu"`) bahwa SEMUA 9 kata jenjang pendidikan (sd/smp/sma/universitas/kampus/tk/paud/bimbel/tempat les) — bukan cuma "universitas" — berisiko false-positive karena menyebut jenjang pendidikan sambil tanya eligibilitas academy adalah pola WAJAR untuk academy ini spesifik. Opsi (b) dipilih (bukan hapus total/terima apa adanya): 9 kata dipindah ke `EDUCATION_LEVEL_KEYWORDS` terpisah dengan guard — ditolak HANYA kalau kalimat TIDAK JUGA menyebut konteks academy eksplisit (`daftar`/`kelas`/`academy ini`/`akademi ini`/`disini`/`di sini`). Kata OOD lain yang muncul bersamaan tetap menolak seperti biasa (dicek terpisah, independen dari guard ini). Diverifikasi: 6/6 kalimat positif sekarang lolos (bukan lagi `out_of_domain_detector`); 3/3 kontrol negatif (OOD murni tanpa konteks academy) tetap tertolak benar.

**#38 — RapidFuzz membajak OOD check untuk "cara daftar jadi X", FIXED, commit `9c4d7b4`.** Ditelusuri persis: BUKAN masalah urutan seperti Bug C Tahap A (`is_out_of_domain_query()` sudah by design diposisikan setelah RapidFuzz). Akar masalah: key `EXACT_QA` pendek generik `"cara daftar"` (2 kata) fuzzy-match SEMUA kalimat berawalan "cara daftar jadi ..." pada WRatio ~90%, tak peduli kata di ujung kalimat (dikonfirmasi trace langsung: `"cara daftar jadi dokter"`/`"kucing"`/`"pilot"` semua top-match `"cara daftar"` di 90.0% persis). Cakupan diuji SEMPIT: 14/14 kata OOD (lama+baru) kena pola ini, tapi 0/12 kena untuk template lain (`"mau daftar jadi X"`, `"gimana caranya jadi X"`, `"berapa biaya X"`, `"dimana lokasi X"`). Fix: guard `is_out_of_domain_query()` DI DALAM blok RapidFuzz (bukan decorator seperti Bug C Tahap A — RapidFuzz bukan fungsi `is_*_query()` boolean, tapi blok kode inline), tepat setelah kandidat terbaik dipilih, sebelum dipakai membangun response. Kalau OOD, skip hasil RapidFuzz, lanjut ke layer berikutnya. Diverifikasi: 14/14 kata pola "cara daftar jadi X" sekarang tertolak benar.

**#32 — `schedule_info` tidak masuk ranking untuk "besok ada kelas", FIXED, commit `5d68ca9`.** Root cause dikonfirmasi via `predict_proba` langsung: `"besok"`/`"lusa"` menghasilkan probabilitas NB **IDENTIK** untuk kalimat yang sama — bukti keduanya 100% OOV di TF-IDF vocab (0 sinyal), klasifikasi murni ditentukan kata lain (`"kelas"`, berat ke `program_info` pasca Tahap 1). `"minggu depan ada kelas ga"` yang KEBETULAN benar sebelumnya ternyata karena homograf "minggu" = nama hari "Minggu" (Sunday) yang sudah dikenali `ENTITY_PATTERNS["hari"]` — bukan pemahaman waktu relatif yang genuine. Dikonfirmasi TIDAK tumpang tindih dengan fix `_ensure_clarification_candidates()` (top-up) — itu SUDAH bekerja benar (mempertahankan kandidat yang ditemukan); masalah #32 terjadi SATU LAPIS SEBELUM top-up (refine_intent()/NB tidak pernah MENGHASILKAN schedule_info sebagai kandidat sama sekali). Fix MEKANISME (bukan retrain), pola identik Temuan 2: `ENTITY_PATTERNS["waktu_relatif"]` baru (`besok|lusa|nanti|minggu depan|bulan depan`) + boost di `refine_intent()` (gate `_has_schedule_context()` sama seperti hari/jam). Diverifikasi: `"besok ada kelas ga"`/`"lusa ada kelas ga"` sekarang `schedule_info` dengan jawaban benar (bandingkan Sabtu); `"minggu depan ada kelas ga"` (kasus kebetulan lama) TETAP benar, tidak regresi.

**Scan tambahan — `become_model_info↔homepage_info`, FIXED, commit `90082f9`.** Status SEBELUM fix: TIDAK berubah dari laporan awal (masih 4x tertukar: 2+2), wajar karena tidak ada fix hari ini yang menyentuh training content pasangan ini. Contoh dikonfirmasi ulang: `become_model_info→homepage_info`: `"foto dikirim kemana"`, `"why choose academy"` (kurang vocabulary become_model_info yang kuat, "academy" menarik ke homepage_info); `homepage_info→become_model_info`: `"portfolio karier"`, `"pencapaian karier model"` (kata "karier"/"portfolio"/"model" dominan di training become_model_info, padahal kalimat ini soal pencapaian ACADEMY sendiri bukan panduan karier pribadi calon model) — genuine semantic overlap terkonfirmasi ulang. User pilih opsi (b) atas rekomendasi (c): field-level guard TANPA retrain. **Klarifikasi desain penting ditemukan saat implementasi**: karena ini salah klasifikasi INTENT TOP-LEVEL NB (bukan soal field/variant selection DALAM SATU intent seperti Temuan 3), fix yang benar ada di `refine_intent()` (`nlu_engine.py`, LAYER SAMA seperti boosting hari/jam/waktu_relatif) — BUKAN `knowledge_retriever.py` field-scoring (yang cuma mencari DALAM intent yang SUDAH dipilih NB, tidak bisa mengarahkan ke intent lain). Fungsi baru `_resolve_become_model_vs_homepage()`: koreksi frasa sempit untuk 4 pola terkonfirmasi, dengan guard negatif (framing personal eksplisit: `saya`/`aku`/`jadi model`/`cara`) supaya tidak menangkap kalimat legitimate lain yang kebetulan pakai kata serupa. **2 bug ditemukan+diperbaiki SAAT verifikasi (bukan lolos ke commit)**: (a) confidence tidak ikut di-boost bersama label — ditemukan 3/4 kasus masih jatuh ke `clarification` meski label sudah benar, karena confidence asli serendah 0.46 tetap di zona ambigu; diperbaiki dengan `max(confidence, 0.70)` sama seperti pola hari/jam/waktu_relatif; (b) `"portfolio karier"` awalnya tidak tertangkap sama sekali (rule pertama cuma cek "pencapaian"/"prestasi"+"karier") — diperluas juga cek "portfolio"+"karier". Diverifikasi: 4/4 kalimat yang tadi tertukar sekarang diklasifikasi ke intent yang benar.

**Interaksi antar fix (dicek sebelum eksekusi, dikonfirmasi TIDAK ada konflik):** #37↔#38 sinergi (keduanya pakai `is_out_of_domain_query()`, dikerjakan #37 dulu sesuai rencana supaya #38 diverifikasi dengan versi final). #32 dan Scan tambahan berjalan di jalur kode terpisah total dari OOD (`nlu_engine.py` vs `app.py`) dan dari satu sama lain (intent berbeda) — 0 interaksi. Opsi retrain (yang TIDAK dipilih untuk Scan tambahan) akan jadi satu-satunya item berisiko lebar — tidak relevan karena opsi (b) non-retrain yang dipakai.

**Verifikasi gabungan (isolasi before/after, SEMUA 4 fix sekaligus):** regression suite 94 query — **94/94 SAMA (intent+source)**, 0 regresi. Detail run sebelumnya (perbandingan reply-text juga): 90/94 identik teks persis, 4 rotasi wrapper benign (intent+source sama di kedua sisi). Re-verifikasi SEMUA fix NB-dependent hari ini (Bagian 1, Bug C Tahap A 13 kata lama, Temuan 1/2+3+5/6, BUG-8 33 tema, sampel Tahap 2) — semua tetap benar setelah keempat fix.

**Proses commit:** karena #37+#38 sama-sama di `app.py` dan #32+Scan-tambahan sama-sama di `nlu_engine.py`, tiap pasangan diisolasi via temporary-revert-lalu-reapply (bukan `git add -p`) untuk memastikan 4 commit terpisah yang bersih — disertai smoke-test ulang setelah proses stitch selesai, sebelum commit final.

---

## 4. Regression Suite

**File:** `chatbot_hybrid/regression_suite.py` (pertama kali commit `f9d5235`, mode `--ignore-wrapper` ditambahkan di `c44ef74`, mode `--tolerate-variant-tie` + `compare_tolerant_variants()` ditambahkan di `56563c1`).

**Baseline yang ADA di repo (persisten, ter-commit):**
- **`chatbot_hybrid/regression_baseline_post_bagianA_bagianC_fix.json`** (commit `2643437`) — **BASELINE RUJUKAN TERBARU, PAKAI INI untuk audit berikutnya.** Snapshot 94 query, diambil SETELAH fix Bagian A (A1, A3) + Bagian C (C1, C2, C5) sesi ini. Mencakup SEMUA fix sampai sesi ini. Diverifikasi self-consistent 3x run berturut-turut → 94/94 SAMA dengan `--ignore-wrapper --tolerate-variant-tie`.
- `chatbot_hybrid/regression_baseline_post_variant_tie_fix.json` (commit `2563da0`) — baseline SEBELUMNYA, masih valid sebagai arsip histori (mencakup Batch 1-4, Tahap 4-5, Grup A-D, fix tie-break, Bagian 4) tapi SEKARANG akan selalu tunjukkan 1 "BERUBAH" (drift A3 yang sah, lihat Bagian 5) — jangan dipakai lagi sebagai baseline rutin.
- `chatbot_hybrid/regression_baseline_post_batch1.json` (commit `70b94ab`) — snapshot LAMA, diambil SETELAH Batch 1 saja (fix BUG-1/2/4), SEBELUM Batch 2-4/Tahap 4-5/Grup A-D/fix tie-break. **Dipertahankan sebagai arsip histori** (bukti before/after tiap batch dari awal), TAPI jangan dipakai lagi sebagai baseline pembanding rutin — akan selalu menunjukkan 5 "BERUBAH" yang sudah dijelaskan di bawah (bukan regresi, cuma baseline-nya sendiri yang basi).

**Baseline yang PERNAH dipakai tapi TIDAK persisten (cuma di scratchpad sesi, sudah hilang):**
- `baseline_pre_batch1.json` — snapshot sebelum Batch 1, dipakai sekali untuk membuktikan before/after Batch 1 sendiri, tidak pernah di-commit ke repo.

**Cara pakai (standar mulai sekarang):**
```bash
# Jalankan semua 94 query, cetak ke stdout saja:
python regression_suite.py

# Jalankan + simpan hasil + bandingkan dengan baseline TERBARU
# (--ignore-wrapper WAJIB, --tolerate-variant-tie WAJIB sejak fix tie-break):
python regression_suite.py --quiet --output hasil.json \
    --compare-against regression_baseline_post_bagianA_bagianC_fix.json \
    --ignore-wrapper --tolerate-variant-tie
```
- `--ignore-wrapper` — abaikan variasi kalimat pembuka/penutup/transisi ACAK dari `nlu_engine.py` (`random.choice` di greeting/transition templates) yang bukan bagian isi jawaban sebenarnya.
- `--tolerate-variant-tie` — **WAJIB dipakai bersama `--ignore-wrapper` sejak fix random tie-break** (lihat Bagian 2 sesi ini). 4 field (`about_academy`, `registration_requirements`, `homepage_info`, `schedule_info`) punya pool varian yang skornya tie untuk query umum — `select_best_variant()` sekarang sengaja memilih ACAK di antara yang tie (bukan lagi selalu varian terpendek), supaya semua varian SSOT terpakai bergantian. Tanpa flag ini, query yang menyentuh 4 field itu akan salah ditandai "BERUBAH" padahal cuma varian pool yang berbeda (bukti: run 5x berturut-turut, `jadwal kelas`/`jadwl kelas kpan` flip-flop antar 2 varian). **Flag ini TETAP memvalidasi keanggotaan pool** (bukan skip buta) — reply yang bukan anggota pool sah tetap ditandai BERUBAH (diverifikasi negatif dengan reply yang sengaja disabotase 1 karakter).

**Terhadap baseline TERBARU (`regression_baseline_post_bagianA_bagianC_fix.json`) dengan kedua flag: seharusnya 94/94 SAMA, 0 BERUBAH.** Kalau ada yang BERUBAH, itu regresi asli — investigasi.

**Terhadap baseline LAMA (`regression_baseline_post_batch1.json`, arsip histori) dengan kedua flag — 5 query masih SELALU "BERUBAH" (turun dari 7 sebelum fix tie-break; 2 query schedule_info sekarang berhasil ditoleransi dengan benar). INI BUKAN REGRESI:**
| Query | Fix yang menyebabkan perubahan |
|---|---|
| `model unavailable` | BUG-3 (Batch 2) — sekarang benar masuk list (kosong, graceful), bukan clarification |
| `model tidak tersedia` | BUG-3 (Batch 2) — sama |
| `model usia 15` | BUG-3+BUG-10 (Batch 2) — sekarang benar list 3 model, bukan NB registration_info |
| `model usia 10-15` | BUG-3+BUG-10 (Batch 2) — sekarang benar list 13 model dengan rentang benar |
| `usia berapa saja model yang terdaftar` | BUG-6 (Batch 4) — sekarang fallback jujur "belum tersedia", bukan count menyesatkan |

(`jadwal kelas` dan `jadwl kelas kpan` — dulu ada di daftar 7, sekarang TIDAK muncul lagi terhadap baseline lama karena `--tolerate-variant-tie` benar mengenali keduanya sebagai varian sah `schedule_info`, bukan perubahan perilaku.)

Kalau suatu saat jumlah "BERUBAH" terhadap baseline TERBARU **lebih dari 0**, atau terhadap baseline LAMA **lebih dari 5**/salah satu dari 5 di atas TIDAK muncul, itu baru perlu diinvestigasi sebagai regresi/perubahan tak terduga.

**Query tambahan yang TIDAK ada di 94-suite** (dipakai manual untuk Grup A-D, Tahap 4/5, dan bug sampingan model_status) — lihat detail di §3, tidak ada file terpisah untuk kumpulan query ini, dijalankan ad-hoc via `test_client()` tiap kali diperlukan.

---

## 5. Backlog terbuka (belum dikerjakan)

1. ~~BUG-7 lapis 2 — typo tolerance "romaja"→"remaja"~~ — **FIXED, commit `dfdb239`.** Lihat Bagian 11 untuk detail lengkap (audit threshold + whitelist eksplisit).
2. **BUG-8** — rekomendasi model berdasar tema (mis. "hijab", "tema laut") tidak difilter sama sekali, `handle_model_recommendation()` cuma ubah kalimat pembuka tanpa filter nyata. Butuh keputusan bisnis (apakah fitur tema perlu dibangun, atau cukup jujurkan ke user bahwa tema belum didukung). **DITAHAN sengaja di sesi ini** (sama seperti BUG-7) — belum diaudit ulang, masih backlog, audit-only kalau dikerjakan (butuh keputusan bisnis, bukan cuma teknis).
3. ~~5 entry `REFERENCE_MAP`... `di sana`, `disana`, `yang tadi`, `yang tersebut`, `tadi`~~ — **FIXED Bagian 5 (C1), commit `f320d10`.**
4. ~~Dead-code entry `"info itu"` di `REFERENCE_MAP`~~ — **FIXED Bagian 5 (C2), commit `1901d85`.**
5. ~~2 gap keyword pre-existing (`schedule_info.location_only`, `contact_admin.whatsapp`)~~ — **FIXED Bagian 5 (C5), commit `9d2714b`.**
6. ~~3 blok inisialisasi `openai_client` saling menimpa~~ — **FIXED Bagian 6 (C4), commit `bc88ce8`.**
7. **`GEMINI_API_KEY` dead config** — ada di `.env` (`chatbot_hybrid/.env`, isinya masih placeholder `isi_api_key_gemini_kamu`), tidak dipakai kode manapun. Dikonfirmasi ulang Bagian 5 (C3) — `.env` sengaja TIDAK disentuh (di luar git tracking, config user). Masih perlu diputuskan: implementasikan fallback OpenAI→Gemini beneran, atau hapus dari `.env` supaya tidak membingungkan.
8. **`technical`/`join_registration_info` stale di `label_mapping.json`** — **WON'T FIX**, dampak nol (file ini terbukti hanya dibaca 1 endpoint informasional `/intents`, tidak pernah memengaruhi routing).
9. **Tahap 6 — refactor `chat()` jadi modular** — **BELUM DIKERJAKAN SAMA SEKALI**. `chat()` saat ini adalah satu fungsi raksasa (~1000+ baris) dengan banyak layer sekuensial dan (dikonfirmasi Tahap 2) setidaknya 1 blok kode duplikat/tidak terjangkau (Layer "2.1-2.3" di app.py yang secara struktural tidak pernah dieksekusi karena Layer 4 sudah `return` duluan untuk kondisi identik — belum pernah dihapus). Murni maintainability, DITUNDA karena risiko tinggi (menyentuh struktur inti routing) — perlu sesi terpisah dengan rencana matang.
10. **Bagian 1 sesi ini**: tidak ditemukan bug baru (stale process, sudah confirmed resolved dengan sendirinya) — tidak ada item baru untuk ditambahkan di sini.
11. **Bagian 2 sesi ini**: root cause "layer cache terpisah" ternyata random tie-break starvation di `select_best_variant()` — **SUDAH DIPERBAIKI**, lihat §3 Bagian 2 dan commit `cab631a`/`56563c1`/`2563da0`. Logging debug sementara yang dipasang untuk investigasi ini juga **sudah dibersihkan** (commit `30b5739`) setelah root cause terbukti dan diperbaiki. Tidak ada item terbuka dari investigasi ini.
12. **Bagian 3 sesi ini**: stale process Flask terulang (kedua kalinya) setelah fix Bagian 2 di-commit — proses lama belum sempat restart. **SUDAH DIPERBAIKI PERMANEN**: Flask sekarang jalan dengan `use_reloader=True` (commit `32e5c55`, host/port tetap `0.0.0.0:5000`), jadi kelas masalah ini seharusnya tidak terulang lagi ke depannya. Lihat §3 Bagian 3 untuk detail pembuktian. **Catatan**: reloader ini TIDAK memantau `data/*.json` — edit ke `academy_enhanced.json` tetap butuh restart manual (lihat Bagian 4).
13. **`become_model_info` field `full` punya campuran format list vs prosa** — sejak Bagian 4 sesi ini, pool field `full` berisi 1 variant list bernomor panjang + 2 variant prosa pendek sebagai kandidat bersama untuk query umum "gimana cara jadi model". Diterima apa adanya per keputusan eksplisit user (bukan bug) — evaluasi ulang (mis. pisahkan list ke field terpisah untuk pertanyaan lebih spesifik) kalau UX terasa tidak konsisten di kemudian hari.
14. ~~A5 — pertanyaan ambigu, opsi clarification terlalu sempit~~ — **FIXED Bagian 7, commit `0cceb6c`.**
15. ~~Layer "sensitive keyword detection" cuma 1 string hardcoded, tidak pernah bervariasi~~ — **FIXED (Opsi B), commit `8a92ab1`.** Audit ulang menemukan scope JAUH lebih besar dari deskripsi awal — pesan "hubungi admin soal biaya" ternyata hardcoded di **9 lokasi berbeda** di `app.py`, bukan cuma 1-3. Scoped ke 3 lokasi yang genuinely terhubung ke `is_sensitive_query()`/`sensitive_intent` sendiri: Layer 2 (~3363, dikonfirmasi reachable via `/chat` asli, `source: "keyword_detection"`), NB fallback dict (~3542), dan blok pertama dari sepasang blok duplikat "1.3 Sensitive intent" (~3670). **Blok KEDUA dari pasangan itu (~3687) SENGAJA TIDAK disentuh** — dibuktikan 100% dead code (kondisi sama persis dengan blok pertama yang sudah `return` duluan). Lokasi lain (LAYER 3 dict `~4173`, kemungkinan bagian dari region dead-code item #9; AI-fallback safety guard `~1148`; `pricing_info` multi-intent handler `~2261`, sudah ditrack terpisah; 2 lokasi lain dengan mekanisme trigger berbeda) TIDAK disentuh, di luar scope fix ini. Tambah `responses.sensitive_intent` (5 varian id+en) ke `academy_enhanced.json`, pola PERSIS sama seperti A3 (`pricing_sensitive`) — reuse `_pick_academy_response()` + tie-break-random yang sudah ada, tidak bikin mekanisme baru. Diverifikasi: variasi 2-3 variant per query (query dgn kata sangat spesifik seperti "cicilan" tetap deterministik ke variant yang relevan — benar, bukan bug), 6x run query sama lewat `/chat` asli menunjukkan 2 variant berbeda muncul nyata ke user. Regression suite 94/94 SAMA.
16. ~~`is_model_count_query()` tidak match pola "X ada berapa?"~~ — **FIXED Bagian 6, commit `758d253`.**
17. ~~Filter "belum tersedia" tidak dikenali sebagai unavailable-filter~~ — **FIXED Bagian 6, commit `909c88e`.**
18. **Multi-intent kehilangan 1 bagian jawaban meski deteksi BENAR — root cause DIKOREKSI, sebagian FIXED.** Diagnosis awal (bug di `response_orchestrator.py`) TERBUKTI SALAH setelah investigasi mendalam (dibuktikan lewat pemanggilan langsung `_answer_for_intent()` per-intent, bukan asumsi) — root cause SEBENARNYA di `modules/knowledge_retriever.py:_score_field()`: fallback matching order-independent (`all(t in q.split() for t in k.split())`) membuat keyword `redirect_intent` (multi-kata) di field TERTENTU salah-tembak kalimat gabungan 2-topik, membajak jawaban satu intent jadi konten intent lain SEBELUM orchestrator sempat melihatnya. Orchestrator sendiri (dedup/priority/sintesis) terbukti bekerja BENAR sesuai desain.
    - **Sub-kasus "syarat+biaya"** (`registration_requirements.payment` field, keyword `"biaya syarat"`) — **FIXED PENUH**, commit `e8d0e2d` (`"biaya syarat"` → `"biaya sebagai syarat"`).
    - **Sub-kasus "jadwal+lokasi"** (`schedule_info.location_only` field, keyword `"di mana jadwal"`) — **FIXED PENUH**, commit `cdbfc9d` (Bagian 9, item #21 Opsi 3). Fix algoritma (bukan tambal keyword lagi) menutup SEMUA varian yang sebelumnya bocor (termasuk varian "dimana" digabung 1 kata) — dikonfirmasi 4/4 kalimat uji sekarang field=0.000, general menang. Known limitation ini RESOLVED, bukan lagi terbuka.
    - **Sub-kasus `registration_requirements.payment`** (2 keyword sisa `"bayar registrasi"`/`"pembayaran registrasi"`, keyword ke-3 `"biaya sebagai syarat"` sudah fixed via `e8d0e2d`) — **FIXED PENUH**, commit `5c4cf13` (Opsi 1). Sempat diasumsikan fix Opsi 3 (`cdbfc9d`) akan menutup ini sekaligus, TERBUKTI SALAH saat itu (exploit-nya literal-adjacent-phrase, bukan token-scatter) — baru benar-benar tertutup setelah Opsi 1 diterapkan. Field-level DAN jawaban gabungan akhir sudah dikonfirmasi benar (2 section terpisah muncul: Syarat Pendaftaran + Biaya & Promo).
19. ~~Multi-intent gagal terdeteksi untuk kombinasi baru ("program+owner", "daftar+program")~~ — **FIXED, commit `82c1154`.** Root cause 2 gap TERPISAH: `is_homepage_info_query()` wajib frasa kaku "X academy" (tidak kenal "ownernya" akhiran -nya); `is_program_query()` asumsi kata "program" muncul duluan (tidak kenal "apa saja programnya" urutan terbalik). Temuan menarik: fungsi `is_owner_query()` (app.py:1218) sudah lama ditulis lengkap dengan keyword lebih fleksibel tapi **0 pemanggil di seluruh codebase** — diaktifkan dengan menambah `or is_owner_query(message)` ke `is_homepage_info_query()`. `is_program_query()` ditambah keyword `"programnya"`. Diverifikasi: 0 false-positive `is_owner_query()` terhadap 94 query regression suite + 17 query dari audit about_academy/homepage_info sebelumnya; end-to-end `/chat` untuk kedua kombinasi DAN kedua versi single-topic-nya semua benar. Regression suite 94/94 SAMA.
20. ~~NB class `registration_info` tidak punya handler konten~~ — **FIXED, commit `33d2093`.** Root cause: bukan bug logic — `"registration_info"` (1 dari 10 kelas NB asli) tidak ada di `knowledge_fields`/`responses` `academy_enhanced.json` maupun `DEFAULT_ALIAS_MAP`, jadi `select_knowledge_answer()` selalu balik kosong untuk intent ini apa pun confidence NB-nya, NLU engine selalu fallback ke pesan generik. Sebelum fix, diuji empiris 9 query (nonsense/out-of-domain/vague/genuinely-relevan) via `/chat` asli — nonsense & out-of-domain SUDAH benar tersaring sebelum sampai `registration_info` (klaim "1+1 berapa?" dari Bagian 5B TIDAK reproduce lagi, kemungkinan efek fix lain sesi ini); yang genuinely mendarat di `registration_info` dengan confidence berarti TERNYATA genuinely relevan (mis. "gmn caranya join" 0.97) — bukan salah-tembak liar seperti dikira. Fix: 1 baris alias `"registration_info": "registration_steps"` di `DEFAULT_ALIAS_MAP` (pola identik Tahap 4, `f34b1ba`), reuse konten yang sudah ada. TIDAK menyentuh NB/TF-IDF. Diverifikasi: 3 query positif dapat jawaban registrasi asli (bukan lagi "belum tersedia"); 4 query kontrol negatif (2 nonsense, 2 out-of-domain) tetap tersaring benar, TIDAK ikut kebawa alias baru. Regression suite 94/94 SAMA.
21. **FIXED (field-level scoring, 8/8), commit `cdbfc9d` + `5c4cf13` (Bagian 9).** Audit sistemik menyeluruh terhadap SEMUA 41 field (bukan 31 — koreksi hitungan dari audit awal) di 10 intent menemukan 8 field rentan cross-topic hijack + 1 field rentan same-intent mis-selection (6 dari 8 BARU ditemukan, semuanya di `become_model_info.*`). Dua fix diterapkan berurutan: Opsi 3 (`cdbfc9d`, `_score_field()` wajib exact-substring untuk keyword ≥2 kata) menutup 3/8; Opsi 1 (`5c4cf13`, `suppress_redirect_fields` flag di jalur multi-intent) menutup 5/8 sisanya. **Total 8/8 kasus hijack tertutup di level `_score_field()`/`select_knowledge_answer()`**, dikonfirmasi via `_answer_for_intent()` langsung + `/chat` asli untuk jalur single-topic (0 dampak) + regression suite 94/94 SAMA di kedua fix. **CATATAN PENTING:** ini menutup item #21 SESUAI SCOPE-nya (field-level scoring). Tapi untuk 3 dari 8 kasus (`become_model_info` + `schedule_info`/`programs_info`/`photo_upload`), JAWABAN GABUNGAN AKHIR (bukan per-topik) masih cuma tampilkan 1 topik karena isu TERPISAH di `response_orchestrator.py` (dedup) — lihat item #26.

### Backlog dari Bagian 9 (item #21 lanjutan, sesi ini)

25. ~~5 kasus hijack `_score_field()` yang tidak tertutup fix Opsi 3~~ — **FIXED, commit `5c4cf13` (Opsi 1).** Lihat Bagian 9 untuk detail lengkap.
26. ~~Jawaban gabungan akhir untuk 3 kombinasi `become_model_info` cuma tampilkan 1 topik~~ — **FIXED, commit `a8f4a53` (Opsi X-b).** Lihat Bagian 9 untuk detail lengkap (root cause fingerprint, fix filter variant, verifikasi). Catatan: scope fix ini baru `become_model_info.full`, belum full-scan ke field/intent lain untuk pola serupa (lihat catatan "untuk masa depan" di Bagian 9).
27. ~~NB class `model_info` punya celah konten PERSIS SAMA dengan `registration_info` sebelum difix~~ — **FIXED, commit `7fb8d22`.** Lihat Bagian 11 untuk detail lengkap (audit routing dinamis vs statis, alias ke `client_search_model`).
28. **DICEK — dead code terkonfirmasi, tidak ada perubahan (lihat Bagian 11).** 2 lokasi tersisa dengan pesan "hubungi admin soal biaya" hardcoded (`app.py` ~3873, ~4062) dikonfirmasi via runtime line-tracing 100% unreachable (0 baris tereksekusi dari 114 query uji) — sesuai rencana, TIDAK diubah.

### Backlog dari Bagian 12 (Temuan sesi testing manual, sesi ini)

29. **`"berapa jumlah planet di tata surya?"` masih nyasar `location_info`** (confidence 0.87) — di luar 13 keyword out-of-domain yang diotorisasi eksplisit untuk Temuan 3, sengaja tidak ditambah tanpa izin baru.
30. **Multi-intent case masih hijack**: `"saya mau join jadi pilot, gimana caranya dan benefit ikut ini apa?"` → `intents=['registration_steps','benefit_info']` confidence 0.96, topik "pilot" tetap dianggap valid untuk registrasi academy modeling. Root cause SAMA dengan Temuan 3 (tidak ada out-of-domain check di jalur itu), tapi jalur BEDA — `detect_all_topic_intents()`/`handle_multi_intent()` adalah Layer 1 (dicek JAUH lebih awal, sebelum NB bahkan sebelum layer-layer lain), sedangkan detector `is_out_of_domain_query()` (Bagian 12, commit `9645aff`) sengaja diposisikan tepat sebelum NB classifier (jalur single-intent) sesuai scope "18 query" yang diotorisasi eksplisit — TIDAK melindungi jalur multi-intent sama sekali. Perlu keputusan/izin terpisah kalau mau ditutup juga (kemungkinan perlu memanggil `is_out_of_domain_query()` juga di dalam `detect_all_topic_intents()`/`is_multi_intent_query()`, tapi itu menyentuh detektor yang dipakai lebih luas — perlu audit dampak tersendiri).
31. **"kapan" → `schedule_info` (exact-match, Bagian 12, commit `9cecb1a`)** — keputusan confidence-sedang, bukan risk-free (bare "kapan" secara teknis ambigu, tapi perilaku SEBELUMNYA sudah confidently salah ke `location_info` 0.89 sehingga perubahan ini strictly lebih baik). Dicatat untuk evaluasi ulang kalau ada laporan salah-tembak di kemudian hari.

### Backlog dari Tahap 1 (sesi ini)

32. ~~`schedule_info` tidak pernah masuk kandidat ranking untuk pola "besok ada kelas ga"/sejenisnya~~ — **FIXED, commit `5d68ca9`.** Root cause: kata waktu relatif ("besok"/"lusa") 100% OOV di TF-IDF vocab (dikonfirmasi `predict_proba` identik), bukan masalah mekanisme ranking. Fix: `ENTITY_PATTERNS["waktu_relatif"]` + boost `refine_intent()`, pola sama persis hari/jam, tanpa retrain. Lihat "AUDIT GABUNGAN" di atas untuk detail lengkap.

### Backlog dari diagnostik max_features (sesi ini)

33. ~~`data_preparation.py` membuang ~20% kalimat mentah lewat split internal yang hasilnya tidak pernah disimpan/dipakai lagi~~ — **FIXED, commit `e79a4f7`.** Split internal dihapus, 100% data asli (1336 baris) sekarang dipakai untuk augmentasi/training. Lihat subbagian "Fix mekanisme" di atas.
34. ~~Train/inference mismatch untuk singkatan gratitude~~ — **FIXED, commit `e79a4f7`.** `modules/informal_word_map.py` (baru) jadi satu sumber dipakai training DAN live. `"trims"`/`"mksh"` sekarang benar diklasifikasi gratitude secara live. Lihat subbagian "Fix mekanisme" di atas.
35. ~~`become_model_info↔homepage_info` masih tertukar di confusion matrix NB terisolasi~~ — **FIXED, commit `90082f9`.** Fix: `_resolve_become_model_vs_homepage()` baru di `nlu_engine.py`, dipanggil di awal `refine_intent()`, koreksi label berbasis frasa spesifik ("portfolio"+"karier", "foto"+"dikirim", "why choose academy", dst — bukan field-scoring seperti Temuan 3, karena ini kesalahan klasifikasi intent top-level NB) + boost confidence `max(confidence, 0.70)` (bug awal: lupa boost confidence sempat bikin 3/4 kasus tetap jatuh ke clarification, ditemukan+diperbaiki sebelum verifikasi final). Lihat "AUDIT GABUNGAN" di atas untuk detail lengkap.
36. **`nb_trainer.py` punya split 80/20 internal SENDIRI (terpisah dari fix #33) yang membuat model final tidak pernah belajar dari 20% miliknya — `"wassup"`/`"hoi"`/`"yo"`/`"haaii"` konsisten jatuh ke situ.** **DIINVESTIGASI LEBIH LANJUT (lihat subbagian "Investigasi random_state" di atas): opsi "ganti random_state" TERBUKTI TIDAK VIABLE** — diuji 90 seed berbeda, SEMUA (kecuali `337` yang sudah dipakai) menghasilkan leakage 67-75% terhadap test set `evaluation.py` (vs 10.4% di seed `337`). Root cause: `337` dipakai identik di 3 script yang baca sumber data sama persis urutan sama, menghasilkan keselarasan indeks split yang KEBETULAN meminimalkan overlap — bukan properti yang bisa direplikasi dengan seed lain. **TIDAK diubah** (`random_state=337`/`test_size=0.2` dipertahankan). Satu-satunya jalan yang tersisa: koordinasikan split antar `data_preparation.py`/`nb_trainer.py`/`evaluation.py` secara eksplisit (rework arsitektur, bukan 1 baris) — menunggu keputusan user apakah sepadan dikerjakan, atau status ini diterima sebagai known limitation permanen.

### Backlog dari Tahap 2 (perluasan OUT_OF_DOMAIN_KEYWORDS, sesi ini)

37. ~~`"universitas"` (kata dipertahankan sesuai keputusan jenjang pendidikan, Langkah 1 #2) salah tolak pertanyaan legitimate soal kualifikasi pelatih academy~~ — **FIXED, commit `28f856f`.** Opsi (b) dipilih: 9 kata jenjang pendidikan (`sd`, `smp`, `sma`, `universitas`, `kampus`, `tk`, `paud`, `bimbel`, `tempat les`) dipisah dari `OUT_OF_DOMAIN_KEYWORDS` utama ke `EDUCATION_LEVEL_KEYWORDS` + `_ACADEMY_CONTEXT_GUARD_PATTERN` (`daftar|kelas|academy ini|akademi ini|disini|di sini`) — hanya ditolak kalau TIDAK ada guard konteks academy. Risiko awalnya lebih luas dari 1 contoh (semua 9 kata jenjang berisiko sama), makanya fix mencakup semuanya bukan cuma "universitas". Lihat "AUDIT GABUNGAN" di atas untuk detail lengkap.
38. ~~Pola `"cara daftar jadi X"` dibajak `rapidfuzz_matching` SEBELUM sempat sampai `is_out_of_domain_query()`, untuk X apa pun~~ — **FIXED, commit `9c4d7b4`.** Blok RapidFuzz "Layer 1.1" sekarang dibungkus guard `is_out_of_domain_query()` — kalau query terdeteksi OOD, match RapidFuzz diabaikan (skip ke layer berikutnya) alih-alih langsung memberi jawaban registration_steps yang salah. Root cause: `fuzz.WRatio` mencocokkan "cara daftar jadi [APAPUN]" ke key pendek `"cara daftar"` di skor tepat 90.0% terlepas dari kata di belakangnya. Lihat "AUDIT GABUNGAN" di atas untuk detail lengkap.

### Backlog dari Bagian 8 (Admin Panel Laravel, sesi ini)

22. **4 temuan CSS ringan dari audit Task 3 — SENGAJA TIDAK diperbaiki sesi ini** (keputusan eksplisit user, prioritas rendah karena dampak visual minimal/redundan):
    - `min-w-[180px]`/`[160px]`/`[140px]`/`[150px]`/`[170px]`/`[130px]` pada 6 tombol Quick Action dashboard (`admin_chatbot_management.blade.php:85-110`) — dead class (bracket arbitrary-value tidak ada di bundle Tailwind v2.2.19 statis yang dipakai), tombol tetap berfungsi penuh tapi lebar tidak seragam.
    - `min-w-[120px]` pada sel confidence bar dashboard (`admin_chatbot_management.blade.php:228`) — dead class, dampak visual minimal (sel tabel).
    - `min-w-[20px]` pada 5 ikon sidebar (`partials/admin_sidebar_chatbot.blade.php`) — dead class tapi REDUNDAN (ikon sudah punya `w-5` yang berfungsi normal), jadi tanpa dampak visual sama sekali.
    - `line-clamp-4` pada kolom Respons di FAQ Management (`admin_intents.blade.php:121`) — dead class (utility ini baru masuk core Tailwind v3.3), dampak kecil karena teks sudah dipotong duluan oleh JS `shorten(text, 180)` sebelum dirender.
23. **Root cause umum untuk item #22 (dan #1/#2/#7 yang sudah diperbaiki Bagian 8): admin panel memuat Tailwind via bundle CSS statis precompiled `tailwindcss@2.2.19` dari CDN jsdelivr, BUKAN Play CDN (`cdn.tailwindcss.com`) yang JIT-compile class apa saja.** Siapa pun yang menulis syntax Tailwind v3 (notasi bracket arbitrary-value `[...]`, utility `line-clamp-*`, varian yang tidak diaktifkan default seperti `disabled:opacity-*`) akan dapat kode yang terlihat benar secara sintaks tapi **diam-diam 0 efek, tanpa error/warning apa pun** — silent no-op. **Catatan untuk siapa pun yang menulis CSS baru di halaman admin ini ke depannya**: sebelum pakai notasi bracket `[...]` atau utility yang terasa "baru", cek dulu apakah class itu benar-benar ada di `https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css` (bisa langsung `curl` lalu `grep` nama class-nya) — kalau tidak ada, pakai custom CSS kecil di `<style>` lokal file yang sama (pola yang sudah dipakai konsisten di semua halaman admin ini), bukan asumsikan Tailwind akan otomatis meng-compile-nya.
24. **`admin/chatbot-clear-logs` dan sejenisnya di `bootstrap/app.php`'s `validateCsrfTokens(except: [...])` mengecualikan seluruh `chatbot/*` (termasuk `/chatbot/train`) dari CSRF protection** — ditemukan sekilas saat investigasi Task 1 (bukan bug yang diperbaiki sesi ini, sekadar dicatat). Endpoint ini sekarang sudah dilindungi auth+admin middleware (Task 1), jadi risiko CSRF murni untuk endpoint ini sudah berkurang jauh (butuh sesi admin valid dulu), tapi tetap layak dipertimbangkan apakah pengecualian CSRF sebesar itu (`chatbot/*` wildcard, bukan cuma `/chatbot/train`) benar-benar perlu semuanya atau bisa dipersempit.

---

## 6. Daftar commit git lengkap

```
8a92ab1 fix: item #15 - add response variety pool for sensitive_intent (Opsi B)
33d2093 fix: item #20 - alias registration_info to registration_steps in DEFAULT_ALIAS_MAP, closes content gap for NB fallback intent (same pattern as Tahap 4 program_info fix)
82c1154 fix: item #19 - activate dead is_owner_query() in is_homepage_info_query(), add 'programnya' keyword to is_program_query(), fixes multi-intent + single-topic detection for reversed/suffixed phrasing
a8f4a53 fix: item #26 - filter become_model_info.full to 0-fingerprint variants (var 3) in multi-intent context
5c4cf13 fix: item #21 part 2 - suppress redirect_intent fields in multi-intent path (Opsi 1), closes remaining 5 hijack cases (become_model_info x4, registration_requirements.payment)
cdbfc9d fix: item #21 part 1 - require exact-phrase match for multi-word keywords (Opsi 3), closes location_only + 2 become_model_info hijack cases, 0 regression to 41 genuine fields
c34b608 docs: document Bagian 8 (Admin Panel: security fix, Activity Report rebuild, CSS cleanup)
df6cdd2 fix(admin): repair dead Tailwind v3-style classes on admin chatbot pages; remove orphaned artifacts
519a7be feat(admin): rebuild Activity Report with real data, filters, export, and detail view; remove static Chat Logs mockup
beab450 fix(security): require auth middleware for /chatbot/train route
574c4a1 chore: commit baseline - admin chatbot panel, WIP features (OTP/Contract/Payment/2FA/CloudBackup - belum semua wired/tested), migrations, cleanup
9c024d0 docs: document Bagian 7 (A5 permanent fix, item #18 closed as known limitation)
0cceb6c fix: A5 - broaden clarification options for ambiguous queries
77a2b2a fix: remove schedule_info.location_only keyword causing multi-intent hijack (item #18, partial)
e8d0e2d fix: narrow registration_requirements.payment keyword to avoid multi-intent hijack (item #18)
758d253 fix: recognize "X ada berapa" phrasing in is_model_count_query() (Bagian 5B)
909c88e fix: recognize "belum tersedia" as unavailable-status filter (Bagian 5B)
bc88ce8 fix: consolidate 3 competing openai_client init blocks into 1 (C4)
2643437 test: add regression baseline snapshot post-Bagian-A/C fixes
9d2714b content: fix 2 pre-existing keyword gaps (C5)
1901d85 chore: remove dead REFERENCE_MAP entry "info itu" (C2)
f320d10 fix: apply "no real topic yet" guard to 5 more REFERENCE_MAP pronouns (C1)
a3926ca content: add variant variety to pricing_sensitive pool (A3)
5f5cb14 fix: recognize bare model-name queries with no "model"/"status" keyword (A1)
dcaf3ad content: add owner-only homepage_info variant and new benefits_joining variant
fa018e5 content: add prose-style become_model_info variants for general "how" queries
8c3eec4 content: split registration_steps online/next-step answers from generic list (Grup C pattern)
ae04be8 content: add about_academy variant matching spec wording
32e5c55 chore: enable Flask auto-reload for development to prevent stale process issues
30b5739 chore: remove temporary debug logging from ChatbotController
2563da0 test: add regression baseline snapshot post-variant-tie-fix
56563c1 test: add --tolerate-variant-tie mode to regression suite
cab631a fix: random tie-break for select_best_variant() to prevent permanent variant starvation
602208d docs: add audit progress handoff document
3bc0855 Grup D: add about_academy and homepage_info to ordered_checks + _answer_for_intent (fixes silent drop in multi-intent combinations)
d80ec9d Fix is_model_status_query() false-positive on 'Academy Next Top Model' as sentence subject (negative lookbehind on 'top ')
16aba17 Grup C: split become_model_info variant for yes/no confirmation questions vs how-to steps (deterministic via variant_filter_keywords, both pools isolated)
b494939 Grup A #5: add new 'purpose' field to about_academy knowledge_fields (academy_info.purpose + template, strict_keywords from start)
a097e3a Grup A #2/#4: add source+template for about_academy since/field (concise answers, matches schedule_info pattern)
99f1844 Fix systemic reference-resolution bug: 'itu' wrongly substituted in 'apa itu X' idiom and when no real topic exists (scoped to 'itu' only, other REFERENCE_MAP entries unchanged)
38128fa Fix Grup B: correct KNOWLEDGE_QUERY_ALIASES target for 2 registration queries (registration_requirements -> registration_steps)
20619d4 Tahap 5: add structured logging for OpenAI fallback (attempt/success/error classification, key redaction, no reply change)
ea64e42 Tahap 4: document otp_help/login_help unreachable status (comment-only, no logic change)
f34b1ba Tahap 4: add program_info -> programs_info alias (knowledge_retriever.py DEFAULT_ALIAS_MAP, one line)
8ba010c Tahap 4: add registration_info to INTENT_PRIORITY/SECTION_LABELS (response_orchestrator.py, name-only)
22c982c Cleanup: remove detect_multi_intent()/process_multi_intent() dead code (confirmed 0% reachable, Klarifikasi 1)
a599ee6 Batch 4: fix BUG-9 (hardcoded confidence=0.95 ignored handler's not-found/DB-unreachable state)
396cfe9 Batch 4: fix BUG-6 (is_model_count_query 'berapa' trigger too broad)
7356067 Batch 3: BUG-5 fix - add strict_keywords to 20 fields across 8 intents (config-only, no content change)
ae931d0 Batch 2: fix BUG-3, BUG-10 (age range filter parsing)
c44ef74 Add --ignore-wrapper mode to regression_suite.py (filter random greeting/transition noise)
70b94ab Add regression baseline snapshot post-Batch-1
f9d5235 Batch 1: fix BUG-1, BUG-2, BUG-4 (model detector routing)
7242894 Initial commit
```
