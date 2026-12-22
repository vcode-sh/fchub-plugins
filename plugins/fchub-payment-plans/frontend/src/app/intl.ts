import { type CurrencyFormat, getAppContext } from "@/app/context";

const ZERO_DECIMAL_CURRENCIES = new Set([
	"BIF",
	"CLP",
	"DJF",
	"GNF",
	"ISK",
	"JPY",
	"KMF",
	"KRW",
	"PYG",
	"RWF",
	"UGX",
	"VND",
	"VUV",
	"XAF",
	"XOF",
	"XPF",
]);

function defaultDecimalsForCurrency(currencyCode: string): number {
	return ZERO_DECIMAL_CURRENCIES.has(currencyCode.toUpperCase()) ? 0 : 2;
}

function formatWithCurrencyFormat(amountMinor: number, format: CurrencyFormat): string {
	const decimals =
		Number.isInteger(format.decimals) && format.decimals >= 0
			? Math.min(4, format.decimals)
			: defaultDecimalsForCurrency(format.code);
	const major = Number.isFinite(amountMinor) ? amountMinor / 100 : 0;
	const isNegative = major < 0;
	const fixed = Math.abs(major).toFixed(decimals);
	const [wholePart = "0", fractionPart] = fixed.split(".");
	const groupedWhole = format.thousandSeparator
		? wholePart.replace(/\B(?=(\d{3})+(?!\d))/g, format.thousandSeparator)
		: wholePart;
	const numberText =
		decimals > 0 && fractionPart !== undefined
			? `${groupedWhole}${format.decimalSeparator}${fractionPart}`
			: groupedWhole;

	let formatted: string;
	switch (format.position) {
		case "after":
			formatted = `${numberText}${format.symbol}`;
			break;
		case "before_space":
			formatted = `${format.symbol} ${numberText}`;
			break;
		case "after_space":
			formatted = `${numberText} ${format.symbol}`;
			break;
		default:
			formatted = `${format.symbol}${numberText}`;
			break;
	}

	return isNegative ? `-${formatted}` : formatted;
}

export function formatMoney(
	amountMinor: number,
	currency: string,
	locale: string,
	currencyFormat?: CurrencyFormat,
): string {
	const activeFormat = currencyFormat ?? getAppContext().currencyFormat;
	const code = (currency || activeFormat?.code || "EUR").trim().toUpperCase();

	if (activeFormat && activeFormat.code.toUpperCase() === code) {
		return formatWithCurrencyFormat(amountMinor, activeFormat);
	}

	const decimals = defaultDecimalsForCurrency(code);

	return new Intl.NumberFormat(locale, {
		style: "currency",
		currency: code,
		minimumFractionDigits: decimals,
		maximumFractionDigits: decimals,
	}).format((Number.isFinite(amountMinor) ? amountMinor : 0) / 100);
}

export function formatDateTime(value: string | null | undefined, locale: string, timezone?: string): string {
	if (!value) {
		return "Not set";
	}

	const date = new Date(normaliseDateInput(value));
	if (Number.isNaN(date.getTime())) {
		return value;
	}

	return new Intl.DateTimeFormat(locale, {
		dateStyle: "long",
		timeStyle: "short",
		timeZone: timezone,
	}).format(date);
}

export function formatDate(value: string | null | undefined, locale: string): string {
	if (!value) {
		return "Not set";
	}

	const match = value.trim().match(/^(\d{4}-\d{2}-\d{2})/);
	if (!match) {
		return value;
	}

	const date = new Date(`${match[1]}T00:00:00Z`);
	if (Number.isNaN(date.getTime())) {
		return value;
	}

	return new Intl.DateTimeFormat(locale, {
		dateStyle: "long",
		timeZone: "UTC",
	}).format(date);
}

export function titleCaseSlug(value: string): string {
	return value
		.split(/[_-]/)
		.filter(Boolean)
		.map((part) => part.charAt(0).toUpperCase() + part.slice(1))
		.join(" ");
}

function normaliseDateInput(value: string): string {
	const trimmed = value.trim();
	if (/[zZ]$|[+-]\d{2}:?\d{2}$/.test(trimmed)) {
		return trimmed;
	}

	if (trimmed.includes("T")) {
		return `${trimmed}Z`;
	}

	return `${trimmed.replace(" ", "T")}Z`;
}
