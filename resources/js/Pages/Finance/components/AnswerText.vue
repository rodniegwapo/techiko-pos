<script setup>
import { computed } from "vue";
import { answerInline } from "../composables/answerSections";

/** One line of an AI answer, with its **bold** shown as bold (rendered as text, never as HTML). */
const props = defineProps({ text: { type: String, default: "" } });
const parts = computed(() => answerInline(props.text));
</script>

<template>
    <template v-for="(part, i) in parts" :key="i">
        <strong v-if="part.bold" class="font-semibold">{{ part.text }}</strong>
        <template v-else>{{ part.text }}</template>
    </template>
</template>
