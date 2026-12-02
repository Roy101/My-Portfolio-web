import path from "path";
import react from "@vitejs/plugin-react";
import { defineConfig, type Plugin } from "vite";

// Spam robots also read JavaScript files: every email address in the bundled content (src/content/*.json)
// is written as atob("...") of the reversed address instead of plain text. The page shows it as before.
function scrambleEmails(): Plugin {
  const EMAIL = /"([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})"/g;
  return {
    name: "scramble-emails",
    enforce: "post",
    transform(code, id) {
      if (!/[\\/]src[\\/]content[\\/][^\\/]+\.json$/.test(id.split("?")[0])) return null;
      const out = code.replace(EMAIL, (_, e) => `atob(${JSON.stringify(Buffer.from(e.split("").reverse().join(""), "latin1").toString("base64"))}).split("").reverse().join("")`);
      return out === code ? null : { code: out, map: null };
    },
  };
}

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [react(), scrambleEmails()],
  base: "/", // Base path for assets
  resolve: {
    alias: {
      "@": path.resolve(__dirname, "./src"),
    },
  },
  build: {
    target: "es2020",
    cssMinify: true,
    rollupOptions: {
      output: {
        // Split rarely-changing vendor code into its own long-cached chunk
        manualChunks: {
          "react-vendor": ["react", "react-dom"],
        },
      },
    },
  },
});
