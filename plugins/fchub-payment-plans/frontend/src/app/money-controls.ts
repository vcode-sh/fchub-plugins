const MINOR_UNITS = 100;

interface MoneyInputOptions {
	maxMinorUnits?: number | null;
}

export function minorUnitsToMajor(value: unknown): number {
	const minor = Number(value);

	return Number.isFinite(minor) ? minor / MINOR_UNITS : 0;
}

export function minorUnitsToMajorInput(value: unknown): string {
	return minorUnitsToMajor(value).toFixed(2);
}

export function majorInputToMinorUnits(value: unknown, options: MoneyInputOptions = {}): number {
	if (typeof value === "number") {
		return clampMinorUnits(
			Number.isFinite(value) ? Math.max(0, Math.round(value * MINOR_UNITS)) : 0,
			options.maxMinorUnits,
		);
	}

	const normalised = normaliseMoneyInput(value, options);

	return clampMinorUnits(parseNormalisedMinorUnits(normalised), options.maxMinorUnits);
}

export function normaliseMoneyInput(value: unknown, options: MoneyInputOptions = {}): string {
	const raw = typeof value === "string" ? value.trim() : "";
	if (raw === "") {
		return "";
	}

	const cleaned = raw.replace(/\s+/g, "").replace(/[^\d,.-]/g, "");
	if (cleaned === "" || cleaned.startsWith("-")) {
		return "";
	}

	if (!/\d/.test(cleaned)) {
		return cleaned === "." || cleaned === "," ? "." : "";
	}

	const separatorIndex = Math.max(cleaned.lastIndexOf(","), cleaned.lastIndexOf("."));
	let normalised: string;

	if (separatorIndex >= 0) {
		const wholeSource = cleaned.slice(0, separatorIndex).replace(/\D/g, "");
		const fraction = cleaned.slice(separatorIndex + 1).replace(/\D/g, "").slice(0, 2);
		normalised = `${wholeSource}.${fraction}`;
	} else {
		normalised = cleaned.replace(/\D/g, "");
	}

	const maxMinor = options.maxMinorUnits;
	if (typeof maxMinor === "number" && maxMinor >= 0 && parseNormalisedMinorUnits(normalised) > maxMinor) {
		return minorUnitsToMajorInput(maxMinor);
	}

	return normalised;
}

function parseNormalisedMinorUnits(normalised: string): number {
	if (normalised === "" || normalised === ".") {
		return 0;
	}

	const [whole = "0", fraction = ""] = normalised.split(".");
	const minor = Number(whole || "0") * MINOR_UNITS + Number(fraction.padEnd(2, "0").slice(0, 2));

	return Number.isFinite(minor) ? minor : 0;
}

function clampMinorUnits(value: number, maxMinorUnits?: number | null): number {
	if (typeof maxMinorUnits !== "number" || maxMinorUnits < 0) {
		return value;
	}

	return Math.min(value, maxMinorUnits);
}
