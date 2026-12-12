<script setup>
/**
 * IntegrationWebhookBlock.vue — delivery confirmation panel inside an integration modal.
 *
 * Renders the payload a `webhook` block carries: the address the platform must
 * call, HubGo's secret, the manual setup steps, the last events received and
 * the last error. Drives the `hubgo/v1/webhooks/*` and `shipments/poll` routes
 * without knowing which carrier it shows — every carrier-specific word comes
 * from the backend.
 *
 * @since 3.4.0
 */
import { computed, ref, watch } from 'vue';
import { api } from '../../utils/api';
import { __, sprintf } from '../../utils/i18n';
import BaseButton from '../buttons/BaseButton.vue';

const props = defineProps({
    block: { type: Object, required: true },
});

const emit = defineEmits( [ 'toast', 'refresh' ] );

const state = ref( { ...( props.block.webhook || {} ) } );
const busy = ref( '' );
const showSecret = ref( false );

const log = computed( () => state.value.log || {} );
const events = computed( () => ( Array.isArray( log.value.events ) ? log.value.events : [] ) );
const instructions = computed( () => ( Array.isArray( state.value.instructions ) ? state.value.instructions : [] ) );

const STATUS_LABELS = {
    posted: __( 'Posted' ),
    in_transit: __( 'In transit' ),
    out_for_delivery: __( 'Out for delivery' ),
    awaiting_pickup: __( 'Awaiting pickup' ),
    delivered: __( 'Delivered' ),
    returning: __( 'Returning to sender' ),
    problem: __( 'Delivery problem' ),
    cancelled: __( 'Cancelled' ),
    unknown: __( 'Other event' ),
};

const RESULT_LABELS = {
    delivered: __( 'order marked as delivered' ),
    partial: __( 'waiting for the other parcels' ),
    already_delivered: __( 'order already delivered' ),
    recorded: __( 'progress recorded' ),
    skipped_status: __( 'order status left unchanged' ),
    order_not_found: __( 'no order with this code' ),
};

// The backend rebuilds the card after a settings save, so the panel follows the
// refreshed payload instead of its first snapshot.
watch( () => props.block.webhook, ( value ) => {
    if ( value && ! busy.value ) {
        state.value = { ...value };
    }
} );

/**
 * Copy a value to the clipboard and confirm it.
 *
 * @param {string} value Text to copy.
 * @return {Promise<void>}
 */
async function copy( value ) {
    try {
        await navigator.clipboard.writeText( value );
        emit( 'toast', __( 'Copied to the clipboard.' ), 'success' );
    } catch ( error ) {
        emit( 'toast', __( 'Could not copy. Select the text and copy it by hand.' ), 'error' );
    }
}

/**
 * Run one panel action against the REST API.
 *
 * @param {string} action Busy flag name.
 * @param {Function} request Function returning the request promise.
 * @return {Promise<void>}
 */
async function run( action, request ) {
    if ( busy.value ) {
        return;
    }

    busy.value = action;

    try {
        const response = await request();

        if ( response && response.webhook && Object.keys( response.webhook ).length ) {
            state.value = { ...response.webhook };
        }

        if ( response && response.message ) {
            emit( 'toast', response.message, 'success' );
        }
    } catch ( error ) {
        if ( error.response && error.response.webhook ) {
            state.value = { ...error.response.webhook };
        }

        emit( 'toast', error.message || __( 'The request failed.' ), 'error' );
    } finally {
        busy.value = '';
    }
}

/**
 * Ask the carrier about the open orders now.
 *
 * @return {Promise<void>}
 */
function pollNow() {
    return run( 'poll', () => api.post( 'shipments/poll', { provider: state.value.provider } ) );
}

/**
 * Reload the panel payload.
 *
 * @return {Promise<void>}
 */
function reload() {
    return run( 'reload', () => api.get( `webhooks/${state.value.provider}/status` ) );
}

/**
 * Replace the webhook secret.
 *
 * @return {Promise<void>}
 */
function rotate() {
    if ( ! window.confirm( __( 'Generate a new address? The current one stops working right away, so the platform has to be updated too.' ) ) ) {
        return Promise.resolve();
    }

    return run( 'rotate', () => api.post( `webhooks/${state.value.provider}/secret`, {} ) );
}

/**
 * Create the webhook through the platform API.
 *
 * @return {Promise<void>}
 */
function register() {
    return run( 'register', () => api.post( `webhooks/${state.value.provider}/register`, {} ) );
}

/**
 * Status label of an event.
 *
 * @param {string} status Normalized status.
 * @return {string}
 */
function statusLabel( status ) {
    return STATUS_LABELS[ status ] || status;
}

/**
 * Outcome label of an event.
 *
 * @param {string} result Delivery_Service result.
 * @return {string}
 */
function resultLabel( result ) {
    return RESULT_LABELS[ result ] || result;
}
</script>

<template>
    <div class="rounded-[8px] border border-slate-200 bg-slate-50 px-4 py-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h4 class="m-0 text-[14px] font-semibold text-slate-800">
                    {{ block.title || __( 'Delivery confirmation' ) }}
                </h4>

                <p v-if="block.description" class="mb-0 mt-1 text-[13px] leading-5 text-slate-500">
                    {{ block.description }}
                </p>
            </div>

            <div class="flex flex-wrap gap-2">
                <BaseButton
                    v-if="state.polling"
                    :title="__( 'Check now' )"
                    color="primary"
                    size="sm"
                    :loading="'poll' === busy"
                    :disabled="! state.active || ( !! busy && 'poll' !== busy )"
                    @click="pollNow"
                />

                <BaseButton
                    :title="__( 'Refresh' )"
                    color="outline"
                    size="sm"
                    :loading="'reload' === busy"
                    :disabled="!! busy && 'reload' !== busy"
                    @click="reload"
                />
            </div>
        </div>

        <p
            v-if="! state.active"
            class="mb-0 mt-3 rounded-[8px] border border-amber-200 bg-amber-50 px-3 py-2 text-[13px] leading-5 text-amber-800"
        >
            {{ __( 'Delivery confirmation is off for this integration. Turn it on below and save.' ) }}
        </p>

        <div v-if="state.webhook" class="mt-4 space-y-3">
            <div>
                <span class="block text-[12px] font-semibold uppercase tracking-wide text-slate-500">
                    {{ __( 'Webhook address' ) }}
                </span>

                <div class="mt-1 flex items-center gap-2">
                    <code class="block min-w-0 flex-1 overflow-x-auto whitespace-nowrap rounded-[6px] border border-slate-200 bg-panel px-3 py-2 text-[12px] text-slate-700">
                        {{ state.webhook_url }}
                    </code>

                    <BaseButton :title="__( 'Copy' )" color="outline" size="sm" @click="copy( state.webhook_url )" />
                </div>
            </div>

            <div v-if="state.secret">
                <span class="block text-[12px] font-semibold uppercase tracking-wide text-slate-500">
                    {{ sprintf( __( 'Secret (also accepted in the %s header)' ), state.secret_header ) }}
                </span>

                <div class="mt-1 flex items-center gap-2">
                    <code class="block min-w-0 flex-1 overflow-x-auto whitespace-nowrap rounded-[6px] border border-slate-200 bg-panel px-3 py-2 text-[12px] text-slate-700">
                        {{ showSecret ? state.secret : '••••••••••••••••••••' }}
                    </code>

                    <BaseButton :title="showSecret ? __( 'Hide' ) : __( 'Show' )" color="ghost" size="sm" @click="showSecret = ! showSecret" />
                    <BaseButton :title="__( 'Copy' )" color="outline" size="sm" @click="copy( state.secret )" />
                    <BaseButton
                        :title="__( 'New address' )"
                        color="ghost"
                        size="sm"
                        :loading="'rotate' === busy"
                        :disabled="!! busy && 'rotate' !== busy"
                        @click="rotate"
                    />
                </div>
            </div>

            <div v-if="state.can_register">
                <BaseButton
                    :title="__( 'Register the webhook automatically' )"
                    color="primary"
                    size="sm"
                    :loading="'register' === busy"
                    :disabled="! state.active || ( !! busy && 'register' !== busy )"
                    @click="register"
                />
            </div>

            <ol v-if="instructions.length" class="m-0 list-decimal space-y-1 pl-5 text-[13px] leading-5 text-slate-600">
                <li v-for="( step, index ) in instructions" :key="index">
                    {{ step }}
                </li>
            </ol>
        </div>

        <dl class="mb-0 mt-4 grid grid-cols-1 gap-2 text-[13px] leading-5 sm:grid-cols-2">
            <div v-if="state.webhook">
                <dt class="text-slate-500">{{ __( 'Last webhook received' ) }}</dt>
                <dd class="m-0 text-slate-800">{{ log.last_webhook_at || __( 'Never' ) }}</dd>
            </div>

            <div v-if="state.polling">
                <dt class="text-slate-500">{{ __( 'Last check' ) }}</dt>
                <dd class="m-0 text-slate-800">{{ log.last_poll_at || __( 'Never' ) }}</dd>
            </div>
        </dl>

        <p
            v-if="log.last_error"
            class="mb-0 mt-3 rounded-[8px] border border-rose-200 bg-rose-50 px-3 py-2 text-[13px] leading-5 text-rose-700"
        >
            {{ sprintf( __( 'Last error (%1$s): %2$s' ), log.last_error_at, log.last_error ) }}
        </p>

        <div v-if="events.length" class="mt-4">
            <span class="block text-[12px] font-semibold uppercase tracking-wide text-slate-500">
                {{ __( 'Latest events' ) }}
            </span>

            <ul class="m-0 mt-2 divide-y divide-slate-200 rounded-[6px] border border-slate-200 bg-panel p-0">
                <li
                    v-for="( event, index ) in events"
                    :key="index"
                    class="m-0 flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-[12px] leading-5 text-slate-600"
                >
                    <span>
                        <strong class="text-slate-800">{{ event.code || '—' }}</strong>
                        · {{ statusLabel( event.status ) }}
                        <span v-if="event.order_id">· {{ sprintf( __( 'order #%d' ), event.order_id ) }}</span>
                    </span>

                    <span class="text-slate-500">{{ event.time }} · {{ resultLabel( event.result ) }}</span>
                </li>
            </ul>
        </div>
    </div>
</template>
