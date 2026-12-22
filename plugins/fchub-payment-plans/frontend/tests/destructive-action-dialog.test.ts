import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";

import DestructiveActionDialog from "@/components/destructive-action-dialog.vue";

const stubs = {
	ElDialog: {
		props: ["modelValue", "closeOnClickModal", "closeOnPressEscape"],
		emits: ["close"],
		template: "<div data-test='dialog'><slot /><slot name='footer' /></div>",
	},
	ElButton: {
		props: ["type", "loading", "disabled"],
		emits: ["click"],
		template:
			'<button :data-test="$attrs[\'data-test\'] ?? \'cancel\'" :data-type="type" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
	},
};

describe("DestructiveActionDialog", () => {
	it("emits confirm without auto-closing so parent controls async completion", async () => {
		const wrapper = mount(DestructiveActionDialog, {
			props: {
				modelValue: true,
				title: "Cancel schedule",
				body: "This action cannot be undone.",
				confirmLabel: "Cancel it",
			},
			global: { stubs },
		});

		const confirmButton = wrapper.find('[data-test="confirm"]');
		expect(confirmButton.attributes("data-type")).toBe("danger");

		await confirmButton.trigger("click");

		expect(wrapper.emitted("confirm")).toHaveLength(1);
		expect(wrapper.emitted("update:modelValue")).toBeUndefined();
	});

	it("closes on cancel when idle and blocks dismissal while loading", async () => {
		const idle = mount(DestructiveActionDialog, {
			props: {
				modelValue: true,
				title: "Mark paid",
				body: "Confirm manual payment.",
				confirmLabel: "Mark paid",
				confirmType: "success",
				loading: false,
			},
			global: { stubs },
		});

		expect(idle.find('[data-test="confirm"]').attributes("data-type")).toBe(
			"success",
		);
		await idle.find('[data-test="cancel"]').trigger("click");
		expect(idle.emitted("update:modelValue")).toEqual([[false]]);

		const busy = mount(DestructiveActionDialog, {
			props: {
				modelValue: true,
				title: "Cancel schedule",
				body: "In progress.",
				confirmLabel: "Cancel it",
				loading: true,
			},
			global: { stubs },
		});

		expect(
			busy.find('[data-test="cancel"]').attributes("disabled"),
		).toBeDefined();
		await busy.find('[data-test="cancel"]').trigger("click");
		expect(busy.emitted("update:modelValue")).toBeUndefined();
	});
});
