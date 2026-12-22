import vue from "@vitejs/plugin-vue";
import { fileURLToPath, URL } from "node:url";
import { defineConfig } from "vitest/config";

export default defineConfig({
	base: "./",
	plugins: [vue()],
	resolve: {
		alias: {
			"@": fileURLToPath(new URL("./src", import.meta.url)),
		},
	},
	build: {
		outDir: "../assets/admin",
		emptyOutDir: true,
		target: "es2022",
		manifest: true,
		rollupOptions: {
			input: {
				main: fileURLToPath(new URL("./src/main.ts", import.meta.url)),
			},
		},
	},
	test: {
		environment: "jsdom",
		globals: true,
		setupFiles: ["./tests/setup.ts"],
		alias: {
			"@fluent-cart/vue": "vue",
			"@fluent-cart/ui": fileURLToPath(new URL("./tests/mocks/fluentcart-ui.ts", import.meta.url)),
		},
	},
});
