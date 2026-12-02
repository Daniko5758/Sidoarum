{{-- Atur tema (terang/gelap) sebelum halaman tampil agar tidak berkedip. Pilihan tersimpan di localStorage 'sidoarum-theme' (light, dark, atau system). --}}
<script>
    (() => {
        let pilihan = 'system';
        try { pilihan = localStorage.getItem('sidoarum-theme') || 'system'; } catch {}
        const gelap = pilihan === 'dark' || (pilihan === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
        document.documentElement.dataset.theme = gelap ? 'dark' : 'light';
    })();
</script>
