type TranslateArgs = Array<string | number>;

interface WordPressI18nRuntime {
	__(text: string, domain?: string): string;
	sprintf(format: string, ...args: TranslateArgs): string;
}

declare global {
	interface Window {
		wp?: {
			i18n?: Partial<WordPressI18nRuntime>;
		};
	}
}

const fallbackRuntime: WordPressI18nRuntime = {
	__(text: string): string {
		return text;
	},
	sprintf(format: string, ...args: TranslateArgs): string {
		return simpleSprintf(format, args);
	},
};

function runtime(): WordPressI18nRuntime {
	const globalRuntime = window.wp?.i18n;
	if (
		globalRuntime &&
		typeof globalRuntime.__ === "function" &&
		typeof globalRuntime.sprintf === "function"
	) {
		return globalRuntime as WordPressI18nRuntime;
	}

	return fallbackRuntime;
}

export function __(text: string, domain?: string): string {
	return runtime().__(text, domain);
}

export function sprintf(format: string, ...args: TranslateArgs): string {
	return runtime().sprintf(format, ...args);
}

function simpleSprintf(format: string, args: TranslateArgs): string {
	let sequentialIndex = 0;

	return format.replace(/%((\d+)\$)?([sd%])/g, (match, _position, indexText, type) => {
		if (type === "%") {
			return "%";
		}

		const argIndex = indexText ? Number(indexText) - 1 : sequentialIndex++;
		const value = args[argIndex];
		if (value === undefined) {
			return match;
		}

		return String(type === "d" ? Number(value) : value);
	});
}
