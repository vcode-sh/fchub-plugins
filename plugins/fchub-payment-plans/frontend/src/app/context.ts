export type CurrencySymbolPosition = "before" | "after" | "before_space" | "after_space";

export interface CurrencyFormat {
	code: string;
	symbol: string;
	position: CurrencySymbolPosition;
	decimalSeparator: string;
	thousandSeparator: string;
	decimals: number;
}

export interface AppContext {
	restRoot: string;
	productEndpoint: string;
	scheduleEndpoint: string;
	gatewayDiagnosticsEndpoint: string;
	nonce: string;
	locale: string;
	siteTimezone: string;
	adminPageUrl: string;
	defaultProductId: number;
	pluginVersion: string;
	fluentCartProductRoute: boolean;
	currencyFormat?: CurrencyFormat;
}

declare global {
	interface Window {
		fchubPaymentPlansAdmin?: Partial<AppContext>;
	}
}

let testOverride: Partial<AppContext> | null = null;

const VALID_POSITIONS = new Set<CurrencySymbolPosition>([
	"before",
	"after",
	"before_space",
	"after_space",
]);

function parseCurrencyFormat(raw: unknown): CurrencyFormat | undefined {
	if (!raw || typeof raw !== "object") {
		return undefined;
	}

	const input = raw as Partial<CurrencyFormat>;
	const code = typeof input.code === "string" ? input.code.trim().toUpperCase() : "";
	const symbol = typeof input.symbol === "string" ? input.symbol : "";
	if (!code || !symbol) {
		return undefined;
	}

	const rawPosition = typeof input.position === "string" ? input.position.trim() : "before";
	const position: CurrencySymbolPosition = VALID_POSITIONS.has(rawPosition as CurrencySymbolPosition)
		? (rawPosition as CurrencySymbolPosition)
		: "before";

	const decimalSeparator =
		typeof input.decimalSeparator === "string" && input.decimalSeparator.length > 0
			? input.decimalSeparator
			: ".";
	const thousandSeparator =
		typeof input.thousandSeparator === "string" ? input.thousandSeparator : ",";
	const parsedDecimals = Number(input.decimals);
	const decimals =
		Number.isInteger(parsedDecimals) && parsedDecimals >= 0 && parsedDecimals <= 4
			? parsedDecimals
			: 2;

	return {
		code,
		symbol,
		position,
		decimalSeparator,
		thousandSeparator,
		decimals,
	};
}

export function getAppContext(): AppContext {
	const rawCurrencyFormat =
		testOverride && "currencyFormat" in testOverride
			? testOverride.currencyFormat
			: window.fchubPaymentPlansAdmin?.currencyFormat;

	return {
		restRoot: "https://example.com/wp-json/fchub-payment-plans/v1/",
		productEndpoint: "https://example.com/wp-json/fchub-payment-plans/v1/products/",
		scheduleEndpoint: "https://example.com/wp-json/fchub-payment-plans/v1/schedules/",
		gatewayDiagnosticsEndpoint: "https://example.com/wp-json/fchub-payment-plans/v1/diagnostics/gateways",
		nonce: "",
		locale: "en_US",
		siteTimezone: "UTC",
		adminPageUrl: "https://example.com/wp-admin/admin.php?page=fchub-payment-plans",
		defaultProductId: 0,
		pluginVersion: "1.0.0",
		fluentCartProductRoute: false,
		...window.fchubPaymentPlansAdmin,
		...testOverride,
		currencyFormat: parseCurrencyFormat(rawCurrencyFormat),
	};
}

export function setAppContextForTests(context: Partial<AppContext> | null): void {
	testOverride = context;
}
