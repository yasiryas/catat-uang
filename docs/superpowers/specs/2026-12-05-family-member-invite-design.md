# Desain: Tambah Anggota Keluarga Seperti Gmail

Tanggal: 2026-12-05
Status: menunggu persetujuan

## Tujuan

Kepala keluarga menambah anggota lewat satu kolom pencarian:

- Ketik nama/email → muncul saran akun yang sudah terdaftar → pilih → kirim undangan.
- Ketik email yang belum terdaftar → opsi "Undang via email". Penerima klik tautan, daftar dengan email yang sudah terisi, lalu otomatis masuk keluarga.

## Non-tujuan

- Verifikasi kepemilikan email (aplikasi belum memakai `MustVerifyEmail`).
- Undangan massal/CSV.
- Peran baru selain admin/anggota.
- Menggabungkan data pribadi anggota ke buku keluarga.

## Pendekatan

**A. Pakai ulang `family_invitations` + halaman undangan publik (dipilih).** Undangan sudah punya email, token hash, kedaluwarsa, dan status. Yang ditambah hanya: pencarian akun, pengiriman ke email tanpa akun, halaman undangan yang bisa dibuka tamu, dan alur daftar dengan email terisi.

**B. Buat akun placeholder untuk email yang diundang.** Ditolak: mengotori tabel `users`, bentrok dengan aturan unik email, dan data bisa ikut terbawa.

**C. Hanya akun terdaftar, email asing diminta daftar manual.** Ditolak: tidak memenuhi "undang via email".

## Alur

### 1. Pencarian akun

`GET family/members/search?q=` — hanya admin, throttle, minimal 2 karakter.
Cocokkan nama atau email, maksimal 8 hasil. Kecualikan anggota keluarga sendiri.
Setiap hasil: `id`, `name`, `email`, `status` (`available` / `other_family`).
Hanya tampilkan nama dan email; tidak ada data sensitif.

### 2. Kirim undangan

`POST family/invite` tetap menerima `email`.

- Akun ada dan belum punya keluarga → undangan + notifikasi mail (seperti sekarang).
- Email belum terdaftar → undangan + notifikasi mail ke alamat itu, dengan varian "daftar dulu".
- Sudah di keluarga ini / keluarga lain → 422 dengan pesan jelas.

### 3. Halaman undangan publik

`family.invitations.show` dipindah keluar middleware `auth`, tetap `signed`.

- Tamu: lihat nama keluarga, pengundang, email tujuan, masa berlaku.
  - Akun sudah ada → tombol "Masuk untuk menerima" (login lalu kembali ke halaman ini).
  - Belum ada akun → tombol "Daftar untuk bergabung" ke `register?invitation=…&token=…`.
- Sudah login: tombol Terima/Tolak seperti sekarang; email tidak cocok → pesan error.
- Terima/Tolak tetap wajib login.

### 4. Daftar lewat undangan

`GET register` membaca `invitation` + `token`, memvalidasi undangan, lalu:

- Menyimpan konteks undangan di session.
- Mengisi email otomatis dan membuatnya read-only.
- Menampilkan banner "Anda diundang ke keluarga X".

`POST register` membuat akun, lalu langsung menerima undangan (status `accepted`, user masuk keluarga) dan membersihkan session.

Daftar dengan Google: konteks undangan di session dipakai di callback. Kalau email Google sama dengan email undangan → otomatis gabung. Kalau beda → login biasa dan undangan tetap menunggu.

### 5. UI keluarga

Ganti form email dengan input typeahead:

- Ketik → debounce 250 ms → daftar saran (avatar inisial, nama, email).
- Akun di keluarga lain tampil nonaktif dengan label.
- Ketik email baru → opsi "Undang {email} via email".
- Pilih → chip "akan diundang" → tombol "Kirim Undangan".
- Daftar "Undangan Menunggu" (email, kedaluwarsa, tombol Batalkan) agar admin tahu status email yang belum mendaftar.

### 6. Notifikasi

`FamilyInvitationNotification` menerima flag "butuh daftar":

- Penerima terdaftar: teks dan tombol seperti sekarang.
- Belum terdaftar: sapaan umum, penjelasan singkat, tombol "Daftar & Bergabung".
- Pengiriman ke email tanpa akun memakai `Notification::route('mail', $email)` dan tidak boleh memakai `$notifiable->name`.

## Perubahan teknis

- `routes/web.php`: route pencarian, undangan publik, batal undangan.
- `FamilyController`: `search()`, `destroyInvitation()`, `showInvitation()` menangani tamu.
- `FamilyService`: `inviteMember()` mendukung email tanpa akun, `findCandidates()`, `cancelInvitation()`, `pendingInvitationFor()`.
- `InviteFamilyMemberRequest`: tetap validasi email.
- `RegisteredUserController`: prefill + auto-join dari konteks undangan.
- `GoogleAuthController`: gabung otomatis bila email cocok.
- `FamilyInvitationNotification`: varian daftar.
- `resources/views/family/index.blade.php` + `resources/js/app.js`: typeahead, chip, daftar undangan menunggu.
- `resources/views/family/invitation.blade.php`: tampilan tamu.
- `resources/views/auth/register.blade.php`: email read-only + banner undangan.
- Tanpa migrasi baru.

## Risiko

- Belum ada verifikasi email: pemegang tautan bisa mendaftar dengan email yang diundang. Mitigasi: tautan bertanda tangan, rahasia, sekali pakai, kedaluwarsa 3 hari, dan email saat daftar harus sama. Verifikasi email bisa jadi pekerjaan terpisah.
- Pencarian akun hanya untuk admin dan hasil dibatasi agar tidak jadi alat enumerasi.
- Pengiriman email produksi bergantung SMTP server; perlu dicek sebelum rilis.

## Verifikasi

- Feature test: pencarian (admin/non-admin, filter anggota), undangan email terdaftar dan belum, halaman tamu, daftar lewat undangan (email cocok/beda, token salah/kedaluwarsa), Google cocok/beda, batal undangan.
- Perintah: `php artisan test`, `npm run build`, `php artisan view:cache`, `vendor/bin/pint --test`.
