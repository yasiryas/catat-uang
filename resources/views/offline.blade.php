<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Luring - KeuanganApp</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    @vite(['resources/css/app.css'])
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-900 min-h-screen flex items-center justify-center px-4">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 max-w-md w-full p-6 text-center">
        <div class="mx-auto flex items-center justify-center w-16 h-16 rounded-full bg-slate-100 mb-4">
            <x-ledger-icon name="wifi-off" class="w-8 h-8 text-slate-600" />
        </div>
        <h1 class="text-xl font-bold">Anda sedang luring</h1>
        <p class="text-slate-500 mt-2 text-sm leading-relaxed">
            Koneksi internet tidak tersedia. Periksa kembali koneksi Anda, lalu coba muat ulang halaman.
        </p>
        <button onclick="location.reload()"
            class="mt-6 inline-flex items-center justify-center w-full rounded-lg bg-blue-600 px-3 py-2 text-white font-semibold hover:bg-blue-700 transition shadow-sm">
            Coba Lagi
        </button>
    </div>
</body>
</html>