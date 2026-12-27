import FleetbaseAdapter from '@fleetbase/ember-core/adapters/application';

export default class ApplicationAdapter extends FleetbaseAdapter {
    getResponseErrors(payload) {
        if (payload?.errors && typeof payload.errors === 'object' && !Array.isArray(payload.errors)) {
            const validationMessages = Object.values(payload.errors).flat().filter((message) => typeof message === 'string' && message.trim());
            if (validationMessages.length) return validationMessages;
        }

        if (!Array.isArray(payload?.errors)) {
            const message = payload?.error ?? payload?.message;
            if (typeof message === 'string' && message.trim()) return [message];
        }

        return super.getResponseErrors(payload ?? {});
    }
}
