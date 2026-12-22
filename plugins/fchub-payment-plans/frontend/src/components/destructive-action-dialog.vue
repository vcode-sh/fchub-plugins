<script setup lang="ts">
const props = withDefaults(
	defineProps<{
		modelValue: boolean;
		title: string;
		body: string;
		confirmLabel: string;
		confirmType?: "danger" | "success" | "primary";
		loading?: boolean;
	}>(),
	{
		confirmType: "danger",
	},
);

const emit = defineEmits<{
	"update:modelValue": [value: boolean];
	confirm: [];
}>();

function close(): void {
	if (!props.loading) {
		emit("update:modelValue", false);
	}
}

function confirm(): void {
	emit("confirm");
}
</script>

<template>
	<el-dialog
		:model-value="props.modelValue"
		:title="props.title"
		:close-on-click-modal="!props.loading"
		:close-on-press-escape="!props.loading"
		width="420px"
		@close="close"
	>
		<p>{{ props.body }}</p>
		<template #footer>
			<div class="dialog-footer">
				<el-button :disabled="props.loading" @click="close">Cancel</el-button>
				<el-button
					data-test="confirm"
					:type="props.confirmType"
					:loading="props.loading"
					@click="confirm"
				>
					{{ props.confirmLabel }}
				</el-button>
			</div>
		</template>
	</el-dialog>
</template>
