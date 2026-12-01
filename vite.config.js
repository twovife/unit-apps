import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";
import react from "@vitejs/plugin-react";

export default defineConfig({
    plugins: [
        laravel({
            input: "resources/js/app.jsx",
            ssr: "resources/js/ssr.jsx",
            refresh: true,
        }),
        react(),
    ],
    // HP/browser lama (mesin < Chrome 111) tidak paham oklch & color-mix dari Tailwind 4:
    // warna jadi kosong (tombol merah jadi putih). Lightning CSS membuat cadangan rgb.
    css: {
        lightningcss: {
            targets: { chrome: 87 << 16, safari: 14 << 16, firefox: 78 << 16, samsung: 14 << 16 },
        },
    },
    build: {
        cssMinify: "lightningcss",
    },
    server: {
        port: 5174,
        strictPort: true,
        host: "0.0.0.0",
        hmr: {
            host: "localhost",
        },
    },
});
