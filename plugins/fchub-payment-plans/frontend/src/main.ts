import en from "element-plus/es/locale/lang/en";
import "element-plus/es/components/alert/style/css";
import "element-plus/es/components/button/style/css";
import "element-plus/es/components/date-picker/style/css";
import "element-plus/es/components/dialog/style/css";
import "element-plus/es/components/icon/style/css";
import "element-plus/es/components/option/style/css";
import pl from "element-plus/es/locale/lang/pl";
import "element-plus/es/components/select/style/css";
import "element-plus/es/components/switch/style/css";
import "element-plus/es/components/tag/style/css";
import {
	ElAlert,
	ElButton,
	ElDatePicker,
	ElDialog,
	ElIcon,
	ElOption,
	ElSelect,
	ElSwitch,
	ElTag,
} from "element-plus";
import { createApp } from "vue";

import App from "@/App.vue";
import { getAppContext } from "@/app/context";
import { createAppRouter } from "@/app/router";
import "@/styles/app.css";
import "@/styles/standalone.css";

const app = createApp(App);
const context = getAppContext();
const locale = resolveElementLocale(context.locale);
const components = [
	ElAlert,
	ElButton,
	ElDatePicker,
	ElDialog,
	ElIcon,
	ElOption,
	ElSelect,
	ElSwitch,
	ElTag,
];

app.use(createAppRouter());
for (const component of components) {
	app.use(component);
}

app.provide("ppElementLocale", locale);
app.mount("#fchub-payment-plans-admin");

function resolveElementLocale(locale: string) {
	const language = locale.toLowerCase().split(/[_-]/)[0] ?? "en";

	return language === "pl" ? pl : en;
}
