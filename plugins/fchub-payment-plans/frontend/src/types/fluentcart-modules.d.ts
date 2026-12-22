declare module "@fluent-cart/vue" {
	export {
		Fragment,
		computed,
		createBlock,
		createCommentVNode,
		createElementBlock,
		createElementVNode,
		createSlots,
		createStaticVNode,
		createTextVNode,
		createVNode,
		defineAsyncComponent,
		defineComponent,
		getCurrentInstance,
		nextTick,
		normalizeClass,
		normalizeStyle,
		onBeforeUnmount,
		onMounted,
		onUnmounted,
		openBlock,
		ref,
		renderList,
		resolveComponent,
		resolveDirective,
		resolveDynamicComponent,
		toDisplayString,
		unref,
		vShow,
		watch,
		withCtx,
		withDirectives,
		withKeys,
		withModifiers,
	} from "vue";
}

declare module "@fluent-cart/ui" {
	import type { Component, DefineComponent } from "vue";

	export interface FluentCartNotify {
		success(message: unknown, title?: string): void;
		error(message: unknown, title?: string, duration?: number | null): void;
		info(message: unknown, title?: string): void;
		notify(
			message: unknown,
			title?: string,
			type?: "success" | "error" | "info" | "warning",
			offset?: number | null,
			duration?: number | null,
		): void;
	}

	export interface FluentCartConfirmOptions {
		confirmButtonText?: string;
		cancelButtonText?: string;
		type?: "success" | "info" | "warning" | "error";
		dangerouslyUseHTMLString?: boolean;
		[key: string]: unknown;
	}

	export interface FluentCartBreadcrumbItem {
		label: string;
		to?: string | Record<string, unknown>;
	}

	export const Notify: FluentCartNotify;
	export function $confirm(
		message: string,
		title?: string,
		options?: FluentCartConfirmOptions,
	): Promise<string>;

	export const Page: DefineComponent<{
		title?: string;
		description?: string;
		breadcrumbs?: FluentCartBreadcrumbItem[];
		header?: "default" | "bar";
	}>;
	export const PageHeading: DefineComponent<{
		title?: string;
		icon?: string;
		to?: Record<string, unknown>;
	}>;
	export const DetailLayout: Component;
	export const Card: {
		Container: DefineComponent<{
			border?: boolean;
		}>;
		Header: DefineComponent<{
			title?: string;
			text?: string;
			border_bottom?: boolean;
			icon?: string;
			title_size?: string;
			img?: string;
		}>;
		Body: Component;
		Footer: Component;
	};
	export const Section: DefineComponent<{
		title?: string;
		description?: string;
		size?: "md" | "sm";
		flush?: boolean;
		divided?: boolean;
	}>;
	export const SettingRow: DefineComponent<{
		label: string;
		description?: string;
		error?: string;
		layout?: "columns" | "inline" | "toggle";
		group?: boolean;
	}>;
	export const SettingsPage: Component;
	export const FluidTab: {
		Tab: Component;
		Item: Component;
	};
	export const Heading: DefineComponent<{
		title?: string;
	}>;
	export const Title: DefineComponent<{
		level?: number | null;
		size?: "lg" | "md" | "sm" | "xs" | null;
	}>;
	export const StatGrid: DefineComponent<{
		columns?: number | null;
	}>;
	export const StatTile: DefineComponent<{
		label: string;
		value?: string | number;
		icon?: string;
		loading?: boolean;
	}>;
	export const Table: Component;
	export const TableWrapper: Component;
	export const Pagination: Component;
	export const Badge: DefineComponent<{
		status?: string;
		text?: string | null;
		hideIcon?: boolean;
		size?: string;
		highContrast?: boolean;
		type?: string;
		icon?: string;
		kind?: string;
	}>;
	export const Alert: DefineComponent<{
		type?: "info" | "success" | "warning" | "error" | "";
		content?: string;
		icon?: string;
		closable?: boolean;
	}>;
	export const EmptyState: DefineComponent<{
		variant?: "empty" | "no-results";
		title?: string;
		text?: string;
		icon?: string;
		size?: "md" | "sm";
	}>;
	export const NotFound: Component;
	export const KeyValue: DefineComponent<{
		label?: string;
		value?: string | number | null;
	}>;
	export const KeyValueList: DefineComponent<{
		layout?: "row" | "stacked";
	}>;
	export const List: Component;
	export const ListItem: Component;
	export const CopyToClipboard: DefineComponent<{
		showMode?: string;
		tooltipText?: string;
		text?: string | number;
		placeholder?: string;
		buttonText?: string;
		tooltipContent?: string;
		placement?: string;
	}>;
	export const DynamicIcon: DefineComponent<{
		name: string;
	}>;
	export const IconButton: Component;
	export const Label: Component;
	export const LabelHint: Component;

	export const CurrencyFormatter: Record<string, unknown>;
	export const Rest: Record<string, unknown>;
	export const Theme: Record<string, unknown>;
	export function formatDate(date: unknown, ...args: unknown[]): string;
	export function dateTimeI18(date: unknown, ...args: unknown[]): string;
	export function useSaveShortcut(): {
		onSave(handler: () => void): void;
	};
	export function handleError(error: unknown, customClass?: string, duration?: number): void;
	export function handleSuccess(message: unknown, customClass?: string, duration?: number): void;
	export function translate(text: string, ...args: unknown[]): string;
}
