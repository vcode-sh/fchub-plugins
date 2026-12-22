/**
 * Moves FluentCart's `.fct-admin-product-header` out of `#fct_admin_menu_holder`
 * into `#fluent_cart_plugin_app` while the Payment Plan product tab is mounted,
 * and restores it cleanly on unmount.
 */
export interface ProductHeaderSyncController {
	sync(): void;
	observe(): void;
	cleanup(): void;
}

export function createProductHeaderSync(): ProductHeaderSyncController {
	let observer: MutationObserver | null = null;

	const sync = (): void => {
		const header = document.querySelector("#fct_admin_menu_holder .fct-admin-product-header");
		const app = document.querySelector("#fluent_cart_plugin_app");

		if (header instanceof HTMLElement && app instanceof HTMLElement && header.parentElement !== app) {
			for (const stale of app.querySelectorAll(':scope > .fct-admin-product-header[data-fchub-moved-header="1"]')) {
				stale.remove();
			}
			header.dataset.fchubMovedHeader = "1";
			app.prepend(header);
		}
	};

	const disconnect = (): void => {
		observer?.disconnect();
		observer = null;
	};

	const observe = (): void => {
		disconnect();
		const holder = document.querySelector("#fct_admin_menu_holder");
		if (!(holder instanceof HTMLElement) || typeof MutationObserver === "undefined") {
			return;
		}
		observer = new MutationObserver(() => {
			sync();
		});
		observer.observe(holder, { childList: true });
	};

	const restore = (): void => {
		const app = document.querySelector("#fluent_cart_plugin_app");
		if (!(app instanceof HTMLElement)) {
			return;
		}
		const holder = document.querySelector("#fct_admin_menu_holder");
		for (const moved of app.querySelectorAll(':scope > .fct-admin-product-header[data-fchub-moved-header="1"]')) {
			if (holder instanceof HTMLElement && !holder.querySelector(".fct-admin-product-header")) {
				moved.removeAttribute("data-fchub-moved-header");
				holder.append(moved);
			} else {
				moved.remove();
			}
		}
	};

	return {
		sync,
		observe,
		cleanup(): void {
			disconnect();
			restore();
		},
	};
}
