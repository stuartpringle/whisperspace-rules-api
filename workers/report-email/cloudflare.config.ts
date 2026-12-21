// Cloudflare Email Worker for reports@whisperspace.com (README.md: setup and the routing rule).
// Deployed with the cf CLI (setup.sh); email only, so no public web address.
import { bindings, defineConfig } from "cf/config";

export default defineConfig({
	worker: {
		name: "whisperspace-report-email",
		compatibilityDate: "2026-11-01",
		entrypoint: "src/index.js",
		workersDev: false,
		env: {
			REPORT_ENDPOINT: bindings.text("https://rules-api.whisperspace.com/character-api/inbound/report-email"),
			// The same value as WS_REPORT_EMAIL_KEY in rules-api/.env; setup.sh uploads it.
			WS_REPORT_EMAIL_KEY: bindings.secret(),
		},
	},
});
