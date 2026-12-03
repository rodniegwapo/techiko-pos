<template>
    <a-modal
        :visible="visible"
        title="Record Payment"
        :confirm-loading="loading"
        :width="modalWidth"
        :style="modalRootStyle"
        :body-style="modalBodyStyle"
        centered
        @ok="handleSubmit"
        @cancel="handleCancel"
    >
        <a-form :model="formData" layout="vertical" ref="formRef">
            <div class="grid grid-cols-1 gap-0 md:grid-cols-2 md:gap-x-4">
            <!-- Amount -->
            <a-form-item
                class="md:col-span-2"
                label="Amount"
                name="amount"
                :rules="[
                    { required: true, message: 'Please enter payment amount' },
                ]"
            >
                <a-input-number
                    v-model:value="formData.amount"
                    :min="0.01"
                    :max="maxAmount"
                    :precision="2"
                    :step="100"
                    style="width: 100%"
                    placeholder="Enter payment amount"
                />
                <div class="text-sm text-gray-500 mt-1">
                    Current balance: ₱{{
                        (customer?.credit_balance || 0).toLocaleString(
                            "en-US",
                            {
                                minimumFractionDigits: 2,
                                maximumFractionDigits: 2,
                            }
                        )
                    }}
                </div>
            </a-form-item>

            <!-- Payment Method -->
            <a-form-item label="Payment Method" name="payment_method">
                <a-select
                    v-model:value="formData.payment_method"
                    placeholder="Select payment method"
                >
                    <a-select-option value="cash">Cash</a-select-option>
                    <a-select-option value="card">Card</a-select-option>
                    <a-select-option value="e-wallet">E-Wallet</a-select-option>
                    <a-select-option value="bank">Bank</a-select-option>
                </a-select>
            </a-form-item>

            <!-- Which of the store's channels it went into: its balance on Where money is goes up. -->
            <a-form-item
                v-if="formData.payment_method !== 'cash'"
                :label="channelLabel"
                name="payment_card_type_id"
                :help="channels.length ? undefined : `No ${channelWord} set up at this store: the payment is recorded, but no channel balance changes.`"
            >
                <a-select
                    v-model:value="formData.payment_card_type_id"
                    :loading="channelsLoading"
                    :disabled="!channels.length"
                    :placeholder="`Choose the ${channelWord}`"
                    data-testid="credit-payment-channel"
                    :options="channels.map((c) => ({ value: c.id, label: c.name }))"
                />
            </a-form-item>

            <!-- Apply to Invoices -->
            <a-form-item
                class="md:col-span-2"
                label="Apply to Invoices (Optional)"
                extra="Ticked invoices are paid first, then the oldest. A smaller amount pays them in part, earliest installment first."
            >
                <a-checkbox-group v-model:value="formData.transaction_ids">
                    <div class="space-y-2 max-h-48 overflow-y-auto">
                        <a-checkbox
                            v-for="invoice in outstandingInvoices"
                            :key="invoice.id"
                            :value="invoice.id"
                        >
                            <div class="flex justify-between w-full">
                                <span>{{
                                    invoice.reference_number ||
                                    invoice.sale?.invoice_number ||
                                    "N/A"
                                }}</span>
                                <span class="ml-4 text-gray-500">
                                    ₱{{
                                        Number(
                                            invoice.remaining ?? invoice.amount
                                        ).toLocaleString("en-US", {
                                            minimumFractionDigits: 2,
                                            maximumFractionDigits: 2,
                                        })
                                    }}
                                    <span
                                        v-if="Number(invoice.paid_amount) > 0"
                                        class="text-xs"
                                        >left</span
                                    >
                                </span>
                            </div>
                        </a-checkbox>
                    </div>
                </a-checkbox-group>
            </a-form-item>

            <!-- Reference Number -->
            <a-form-item label="Reference Number" name="reference_number">
                <a-input
                    v-model:value="formData.reference_number"
                    placeholder="Enter reference number (optional)"
                />
            </a-form-item>

            <!-- Notes -->
            <a-form-item class="md:col-span-2" label="Notes" name="notes">
                <a-textarea
                    v-model:value="formData.notes"
                    :rows="3"
                    placeholder="Enter notes (optional)"
                />
            </a-form-item>
            </div>
        </a-form>
    </a-modal>
</template>

<script setup>
import { ref, computed, watch } from "vue";
import { useMediaQuery } from "@vueuse/core";
import { useCredit } from "@/Composables/useCredit";
import { useDomainRoutes } from "@/Composables/useDomainRoutes";
import { notification } from "ant-design-vue";
import axios from "axios";

const isMdUp = useMediaQuery("(min-width: 768px)");
const modalWidth = computed(() =>
    isMdUp.value ? 600 : "calc(100vw - 24px)",
);
const modalRootStyle = computed(() =>
    isMdUp.value ? {} : { maxWidth: "100vw", top: "12px", paddingBottom: 0 },
);
const modalBodyStyle = computed(() =>
    isMdUp.value ? {} : { maxHeight: "calc(100vh - 120px)", overflowY: "auto" },
);

// Props
const props = defineProps({
    visible: Boolean,
    customer: Object,
    outstandingInvoices: {
        type: Array,
        default: () => [],
    },
    preselectedInvoiceId: {
        type: Number,
        default: null,
    },
});

// Emits
const emit = defineEmits(["close", "saved"]);

// Composable
const { recordPayment, loading } = useCredit();

// Form reference
const formRef = ref(null);

const { getRoute } = useDomainRoutes();

/** The store's active channels of the picked method's kind (GCash for e-wallet…); the only one is picked for you. */
const KIND_FOR_METHOD = { card: "card", "e-wallet": "ewallet", bank: "bank" };
const channels = ref([]);
const channelsLoading = ref(false);
const channelWord = computed(() => ({ card: "card terminal", "e-wallet": "e-wallet", bank: "bank" })[formData.value.payment_method] ?? "channel");
const channelLabel = computed(() => ({ card: "Card terminal", "e-wallet": "Paid into (e-wallet)", bank: "Paid into (bank)" })[formData.value.payment_method] ?? "Channel");

async function loadChannels() {
    const kind = KIND_FOR_METHOD[formData.value.payment_method];
    formData.value.payment_card_type_id = null;
    channels.value = [];
    if (!kind) return;
    channelsLoading.value = true;
    try {
        const { data } = await axios.get(getRoute("payment-card-types.list"), { params: { kind } });
        channels.value = data?.data ?? [];
        if (channels.value.length === 1) formData.value.payment_card_type_id = channels.value[0].id;
    } catch {
        channels.value = [];
    } finally {
        channelsLoading.value = false;
    }
}

// Form data
const formData = ref({
    amount: null,
    payment_method: "cash",
    payment_card_type_id: null,
    transaction_ids: [],
    reference_number: "",
    notes: "",
});

// Max amount computed (coerce balance for min/max + comparisons)
const maxAmount = computed(() =>
    Math.max(0, Number(props.customer?.credit_balance ?? 0))
);

// Reset form when modal opens
watch(
    () => props.visible,
    (visible) => {
        if (visible) {
            formData.value = {
                amount: null,
                payment_method: "cash",
                payment_card_type_id: null,
                transaction_ids: props.preselectedInvoiceId
                    ? [props.preselectedInvoiceId]
                    : [],
                reference_number: "",
                notes: "",
            };
        }
    }
);

watch(() => formData.value.payment_method, loadChannels);

// Submit handler
const handleSubmit = async () => {
    try {
        await formRef.value.validate();

        if (Number(formData.value.amount) > maxAmount.value + 1e-6) {
            notification.error({
                message: "Error",
                description: `Payment amount cannot exceed current balance of ₱${maxAmount.value.toLocaleString(
                    "en-US",
                    {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2,
                    }
                )}`,
            });
            return;
        }

        await recordPayment(props.customer.id, {
            transaction_type: "payment",
            amount: Number(formData.value.amount),
            payment_method: formData.value.payment_method,
            payment_card_type_id:
                formData.value.payment_method !== "cash" ? formData.value.payment_card_type_id ?? undefined : undefined,
            transaction_ids:
                formData.value.transaction_ids.length > 0
                    ? formData.value.transaction_ids.map((id) => Number(id))
                    : undefined,
            reference_number: formData.value.reference_number || undefined,
            notes: formData.value.notes || undefined,
        });

        emit("saved");
    } catch (error) {
        // Error handled in composable
    }
};

// Cancel handler
const handleCancel = () => {
    emit("close");
};
</script>
