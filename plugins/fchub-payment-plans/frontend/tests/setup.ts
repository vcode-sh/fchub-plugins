class ResizeObserverStub {
	observe(): void {}

	unobserve(): void {}

	disconnect(): void {}
}

Object.defineProperty(globalThis, "ResizeObserver", {
	value: ResizeObserverStub,
	writable: true,
});

Object.defineProperty(window, "matchMedia", {
	value: (query: string) => ({
		matches: false,
		media: query,
		onchange: null,
		addListener: () => undefined,
		removeListener: () => undefined,
		addEventListener: () => undefined,
		removeEventListener: () => undefined,
		dispatchEvent: () => false,
	}),
	writable: true,
});

Object.defineProperty(window, "scrollTo", {
	value: () => undefined,
	writable: true,
});
