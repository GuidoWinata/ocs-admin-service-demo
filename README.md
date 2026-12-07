# OCS Central — pengelola rilis desktop

Aplikasi Laravel ini menerima **installer Tauri NSIS Windows x64 (.exe)** dan **signature (.exe.sig)** dari build lokal. Berkas masuk sebagai **draft**, diverifikasi, kemudian admin memublikasikannya. Tauri membaca API Central; React menampilkan pemberitahuan, sedangkan download, verifikasi, backup, penghentian backend, dan instalasi dijalankan native.

## Jalankan di komputer pengembangan ini

Dari PowerShell:

~~~powershell
cd D:\ocs-admin
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\start-local.ps1
~~~

Buka http://127.0.0.1:8091/releases untuk langsung mengunggah installer tanpa membuat akun.

Launcher lokal:

- Hanya mendengarkan pada 127.0.0.1.
- Memakai database MySQL Central yang dikonfigurasi pada .env. Terapkan SQL scripts sebelum menjalankan server.
- Mengaktifkan ekstensi PHP sodium dan pdo_mysql untuk proses ini jika belum aktif.
- Menyediakan batas upload PHP 1 GiB dan memeriksa skema MySQL tanpa perubahan otomatis.
- Mengambil **public key** demo dari %LOCALAPPDATA%\OCS-Development\tauri-demo-keys\update.key.pub. Gunakan -PublicKeyPath untuk memilih public key lain.
- Tidak mengganti kredensial atau isi database MySQL pada .env.
- Tidak berjalan sebagai service Windows. Jalankan kembali perintah tersebut setelah server atau komputer dihentikan.

Upload installer offline berukuran ratusan MB dapat berlangsung lama pada server pengembangan PHP Windows. Dashboard membagi installer menjadi potongan maksimum 1 MiB per request (lebih kecil saat retry) untuk menghindari timeout pembacaan request pada reverse proxy. Jika upload terputus atau halaman dimuat ulang, pilih kembali versi, installer dan signature yang sama pada sesi browser yang sama, lalu klik Upload sebagai draft untuk melanjutkan. Upload sementara tersimpan pada disk rilis privat, terikat pada akun admin atau sesi tamu. Sesi tidak aktif selama 24 jam dibersihkan saat upload baru dimulai; perintah `php artisan ocs:uploads:prune` juga tersedia untuk cleanup manual atau jadwal Dokploy. Maksimum empat upload aktif per penyimpanan, dengan pemeriksaan ruang kosong. Sediakan ruang untuk file sementara dan salinan installer final (minimal dua kali ukuran installer ditambah cadangan). Signature metadata diverifikasi sebelum menerima potongan; installer utuh, checksum, dan signature diverifikasi sebelum draft dibuat. Tidak ada perubahan schema MySQL. Gunakan satu replica dengan volume storage persisten; resume lintas replica atau sesi tamu berbeda belum didukung. UI dan launcher lokal menyediakan batas waktu satu jam; tunggu progress sampai verifikasi draft selesai. Untuk deployment, gunakan web server produksi dan sesuaikan batas serta timeout reverse proxy.

Mode lokal mengizinkan upload dan publikasi tanpa login hanya jika APP_ENV=local, IP dan host loopback, dan OCS_LOCAL_GUEST_ACCESS=true (default). /login dan /setup mengarah langsung ke halaman rilis dalam mode ini. Atur OCS_LOCAL_GUEST_ACCESS=false untuk mengaktifkan kembali autentikasi lokal. Untuk deployment demo di Dokploy, atur `OCS_DEMO_MODE=true` pada Environment dan redeploy. Dashboard langsung terbuka tanpa akun dari jaringan mana pun, `/login` dan `/setup` mengarah ke dashboard, dan upload/publikasi/penarikan rilis tidak membutuhkan login. Gunakan katalog dan signing key demo yang terpisah dari sekolah sungguhan; siapa pun yang dapat membuka situs dapat mengelola rilis. Untuk deployment resmi, gunakan `OCS_DEMO_MODE=false` (default) dan buat akun melalui command interaktif **php artisan ocs:admin email@domain**.

## Alur harian developer

1. Build aplikasi dari D:\ocs-updater menggunakan satu nomor versi stabil baru, misalnya 1.0.4. Build menghasilkan installer dan signature dengan signing key yang sesuai public key aplikasi.
2. Buka Central (login hanya diperlukan jika mode demo dan akses lokal tanpa akun tidak aktif), lalu isi versi, installer .exe, signature .sig, serta catatan pembaruan.
3. Klik **Upload sebagai draft**. Server memverifikasi format executable Windows, Minisign, versi yang ditandatangani, dan checksum.
4. Periksa draft. Link **Download .exe** dan **Signature .sig** tersedia untuk admin.
5. Klik **Publikasikan**. URL download publik ditampilkan, dan API mulai menawarkan versi ini kepada client yang lebih lama.
6. Tauri mengecek versi di latar belakang; React menampilkan popup. Pengguna memilih **Unduh dan pasang** atau **Ingatkan besok**.

Versi dan artefak yang sudah diunggah tidak bisa ditimpa. Jika build berubah, gunakan nomor versi baru. **Tarik rilis** menonaktifkan metadata dan download publik versi tersebut; tindakan ini tidak melakukan downgrade aplikasi yang sudah terpasang.

Pada desktop, pemeriksaan dilakukan setelah backend siap, setiap satu jam, dan saat event koneksi kembali dengan cooldown lima menit. Penundaan popup berlaku 24 jam per versi. Tombol cek manual tetap tersedia.

## API updater

Endpoint yang dimasukkan pada build Tauri:

~~~text
https://DOMAIN-CENTRAL/api/v1/desktop/windows/x86_64/{{current_version}}
~~~

Untuk demo lokal:

~~~text
http://127.0.0.1:8091/api/v1/desktop/windows/x86_64/{{current_version}}
~~~

- Tidak ada versi publik yang lebih baru: **204 No Content**.
- Ada versi baru: **200 JSON** dengan version, notes, pub_date, url, signature.
- signature adalah **isi file .sig**, bukan URL signature.
- Download: /api/v1/desktop/windows/x86_64/artifacts/{version}.
- Signature: /api/v1/desktop/windows/x86_64/artifacts/{version}/signature.
- File yang tidak lengkap menghasilkan 503; draft dan rilis ditarik tidak tersedia pada download publik.
- Versi dipilih secara numerik, sehingga 1.0.10 lebih baru dari 1.0.9.

Di luar mode demo atau akses lokal tanpa akun, upload/publikasi dilindungi login admin dan otorisasi. CSRF serta validasi signature tetap berlaku di semua mode. Metadata dan download rilis publik dapat diakses tanpa login agar updater tidak memerlukan token admin. Berkas berada pada disk privat storage/app/desktop-releases dan dilayani melalui controller; tidak diperlukan storage:link. OCS_RELEASE_STORAGE_PATH dapat dipakai untuk volume penyimpanan lokal lain.

## Skema database MySQL

Sumber skema Central adalah `database/sql-scripts/`, bukan Laravel Migration. Pilih database Central yang benar (contoh `ocs_admin`), lalu jalankan SQL secara manual melalui mysql client atau database management tool, berurutan:

1. `0001_create_users.sql`
2. `0002_create_sessions_and_cache.sql`
3. `0003_create_desktop_releases.sql`
4. `0004_create_queue_tables.sql` (opsional, jika menggunakan database queue)

Gunakan `php artisan ocs:db:check` untuk memeriksa koneksi, tabel, dan kolom yang diperlukan. Docker dan launcher lokal hanya melakukan pemeriksaan ini, tanpa menjalankan DDL. SQL baseline memakai CREATE TABLE IF NOT EXISTS; skema database yang sudah ada dan berbeda perlu dibandingkan terlebih dahulu dan diperbaiki melalui ALTER script baru. Jangan mengubah file SQL yang sudah diterapkan; gunakan nomor urut baru untuk perubahan berikutnya. Cadangkan database sebelum menerapkan perubahan struktur. Simpan catatan script yang sudah diterapkan; belum ada SQL runner atau tracking otomatis.

Database SQLite lokal dari demo lama tidak dihapus atau dipindahkan secara otomatis. Jika ingin mempertahankan rilis demo lama, lakukan import ulang installer/signature ke MySQL Central atau transfer metadata yang sudah diverifikasi secara terpisah.

## Konfigurasi server deployment

Gunakan konfigurasi database server yang valid pada .env, lalu:

~~~text
APP_ENV=production
APP_DEBUG=false
APP_URL=https://DOMAIN-CENTRAL
OCS_DEMO_MODE=false
OCS_TAURI_PUBLIC_KEY=<isi public key Tauri yang sesuai>
~~~

Aktifkan ekstensi PHP sodium dan pdo_mysql. Siapkan database MySQL, terapkan SQL scripts di bawah, lalu periksa skema dan buat akun admin melalui terminal server (akun hanya diperlukan jika mode demo tidak aktif):

~~~powershell
php artisan ocs:db:check
php artisan ocs:admin email@domain
~~~

Pastikan storage dan bootstrap/cache dapat ditulis. Sesuaikan upload_max_filesize=1024M, post_max_size=1026M, batas request reverse proxy/web server, disk, serta timeout upload. Verifikasi installer menggunakan streaming sehingga file besar tidak perlu seluruhnya masuk memori PHP.

Gunakan HTTPS dengan URL download langsung, tanpa halaman login atau redirect. Native updater yang ada menolak redirect. Public key boleh disimpan di Central; **private signing key tetap di komputer developer dan tidak diunggah ke server atau Git**.

Installer demo 1.0.3 menunjuk ke localhost dan menggunakan signing key demo yang sama dengan installer demo sebelumnya. Ini hanya untuk uji pada komputer ini. Sebelum mendistribusikan ke sekolah, build dengan domain Central HTTPS yang sebenarnya. Setelan endpoint tertanam di build, bukan diubah dengan menyalin file .exe ke server.

## Pemeriksaan

Pada instalasi PHP lokal yang belum mengaktifkan ekstensi:

~~~powershell
php -d extension=sodium -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/pest tests/Feature/DesktopReleaseTest.php tests/Feature/ExampleTest.php tests/Unit/TauriSignatureTest.php --compact
~~~

Tests memakai SQLite in-memory dan storage palsu hanya untuk pengujian. Migration PHP lama dipertahankan sebagai fixture untuk test; tidak digunakan saat runtime atau deployment Central. Verifier diuji terhadap format Minisign Tauri **ED** (BLAKE2b512 + Ed25519), termasuk global signature, key ID, versi, perubahan payload, dan signature salah. Format legacy Ed ditolak; gunakan build/sign Tauri CLI saat ini.

Source code dapat dimasukkan ke Git. File .env, database lokal, installer pada storage, dan dependency vendor/node_modules tidak disertakan.
