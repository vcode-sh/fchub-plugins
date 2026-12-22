import { defineComponent, h } from "vue";

export const Notify = {
	success: (_message: unknown, _title?: string): void => {},
	error: (
		_message: unknown,
		_title?: string,
		_duration?: number | null,
	): void => {},
	info: (_message: unknown, _title?: string): void => {},
	notify: (
		_message: unknown,
		_title?: string,
		_type?: string,
		_offset?: number | null,
		_duration?: number | null,
	): void => {},
};

let confirmHandler: (
	message: string,
	title?: string,
	options?: Record<string, unknown>,
) => Promise<string> = () => Promise.resolve("confirm");

export function setConfirmMockForTests(
	handler:
		| ((
				message: string,
				title?: string,
				options?: Record<string, unknown>,
		  ) => Promise<string>)
		| null,
): void {
	confirmHandler = handler ?? (() => Promise.resolve("confirm"));
}

export function $confirm(
	message: string,
	title?: string,
	options?: Record<string, unknown>,
): Promise<string> {
	return confirmHandler(message, title, options);
}

export const Alert = defineComponent({
	name: "FctAlertMock",
	props: {
		type: { type: String, default: "info" },
		content: { type: String, default: "" },
		icon: { type: String, default: "" },
		closable: { type: Boolean, default: false },
	},
	setup(props, { slots }) {
		return () =>
			h(
				"div",
				{
					class: "fct-alert",
					"data-alert-type": props.type,
					role: props.type === "error" ? "alert" : "status",
				},
				slots.default ? slots.default() : props.content,
			);
	},
});

export const Section = defineComponent({
	name: "FctSectionMock",
	props: {
		title: { type: String, default: "" },
		description: { type: String, default: "" },
		size: { type: String, default: "md" },
		flush: { type: Boolean, default: false },
		divided: { type: Boolean, default: false },
	},
	setup(props, { slots }) {
		return () =>
			h("section", { class: "fct-section" }, [
				h("header", { class: "fct-section__header" }, [
					slots.title
						? slots.title()
						: props.title
							? h("h4", props.title)
							: null,
					slots.description
						? slots.description()
						: props.description
							? h("p", props.description)
							: null,
					slots.actions ? slots.actions() : null,
				]),
				h(
					"div",
					{ class: "fct-section__body" },
					slots.default ? slots.default() : [],
				),
				slots.footer
					? h("footer", { class: "fct-section__footer" }, slots.footer())
					: null,
			]);
	},
});

let settingRowCounter = 0;

export const SettingRow = defineComponent({
	name: "FctSettingRowMock",
	props: {
		label: { type: String, default: "" },
		description: { type: String, default: "" },
		error: { type: String, default: "" },
		layout: { type: String, default: "columns" },
		group: { type: Boolean, default: false },
	},
	setup(props, { slots }) {
		const id = `fct-setting-row-${++settingRowCounter}`;
		return () =>
			h(
				"div",
				{ class: "fct-setting-row", "data-setting-label": props.label },
				[
					props.label ? h("label", { for: id }, props.label) : null,
					props.description ? h("p", props.description) : null,
					slots.default ? slots.default({ id }) : null,
					props.error
						? h("p", { role: "alert", class: "fct-setting-error" }, props.error)
						: null,
				],
			);
	},
});

export const StatGrid = defineComponent({
	name: "FctStatGridMock",
	props: {
		columns: { type: Number, default: 4 },
	},
	setup(_props, { slots }) {
		return () =>
			h(
				"div",
				{ class: "fct-stat-grid" },
				slots.default ? slots.default() : [],
			);
	},
});

export const StatTile = defineComponent({
	name: "FctStatTileMock",
	props: {
		label: { type: String, default: "" },
		value: { type: [String, Number], default: "" },
		icon: { type: String, default: "" },
		loading: { type: Boolean, default: false },
	},
	setup(props, { slots }) {
		return () =>
			h("div", { class: "fct-stat-tile", "data-stat-label": props.label }, [
				h("span", { class: "fct-stat-tile__label" }, props.label),
				h("strong", { class: "fct-stat-tile__value" }, String(props.value)),
				slots.footer ? slots.footer() : null,
			]);
	},
});

export const KeyValueList = defineComponent({
	name: "FctKeyValueListMock",
	props: {
		layout: { type: String, default: "row" },
	},
	setup(_props, { slots }) {
		return () =>
			h("dl", { class: "fct-kv-list" }, slots.default ? slots.default() : []);
	},
});

export const KeyValue = defineComponent({
	name: "FctKeyValueMock",
	props: {
		label: { type: String, default: "" },
		value: { type: [String, Number], default: null },
	},
	setup(props, { slots }) {
		return () =>
			h("div", { class: "fct-kv" }, [
				props.label ? h("dt", props.label) : null,
				h(
					"dd",
					slots.default
						? slots.default()
						: props.value !== null && props.value !== undefined
							? String(props.value)
							: "",
				),
			]);
	},
});

export const EmptyState = defineComponent({
	name: "FctEmptyStateMock",
	props: {
		variant: { type: String, default: "empty" },
		title: { type: String, default: "" },
		text: { type: String, default: "" },
		size: { type: String, default: "md" },
	},
	setup(props, { slots }) {
		return () =>
			h("div", { class: "fct-empty-state", "data-variant": props.variant }, [
				props.title ? h("h4", props.title) : null,
				props.text ? h("p", props.text) : null,
				slots.actions ? slots.actions() : null,
			]);
	},
});

export const CopyToClipboard = defineComponent({
	name: "FctCopyToClipboardMock",
	props: {
		text: { type: [String, Number], default: "" },
		showMode: { type: String, default: "" },
		buttonText: { type: String, default: "Copy" },
	},
	setup(props) {
		return () =>
			h(
				"button",
				{
					type: "button",
					class: "fct-copy-btn",
					"data-copy-text": String(props.text),
				},
				props.buttonText,
			);
	},
});

export const Badge = defineComponent({
	name: "FctBadgeMock",
	props: {
		status: { type: String, default: "" },
		text: { type: String, default: "" },
		type: { type: String, default: "" },
		size: { type: String, default: "" },
	},
	setup(props, { slots }) {
		return () =>
			h(
				"span",
				{ class: "fct-badge", "data-badge-type": props.type || props.status },
				slots.default ? slots.default() : props.text || props.status,
			);
	},
});

export function translate(text: string): string {
	return text;
}
