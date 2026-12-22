import vue from "@vitejs/plugin-vue";
import { fileURLToPath, URL } from "node:url";
import { defineConfig } from "vite";

export default defineConfig({
	base: "./",
	plugins: [vue()],
	resolve: {
		alias: {
			"@": fileURLToPath(new URL("./src", import.meta.url)),
			vue: "@fluent-cart/vue",
		},
	},
	build: {
		outDir: "../assets/admin",
		emptyOutDir: false,
		target: "es2022",
		manifest: ".vite/fc-spa-manifest.json",
		rollupOptions: {
			external: ["@fluent-cart/vue", "@fluent-cart/ui"],
			input: {
				"fluentcart-product-route": fileURLToPath(
					new URL("./src/fluentcart-product-route.ts", import.meta.url),
				),
			},
		},
	},
});
