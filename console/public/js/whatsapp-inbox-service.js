/**
 * WhatsAppInboxService — Servicio reutilizable e independiente de bandeja WhatsApp.
 * Puede integrarse en cualquier proyecto pasando { apiBase, getToken }.
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
  } else {
    root.WhatsAppInboxService = factory();
  }
})(typeof self !== 'undefined' ? self : this, function () {
  class WhatsAppInboxService {
    constructor({ apiBase, getToken }) {
      this.apiBase = String(apiBase || '').replace(/\/$/, '');
      this.getToken = typeof getToken === 'function' ? getToken : () => '';
    }

    async request(path, body) {
      const token = this.getToken();
      const response = await fetch(this.apiBase + path, {
        method: body ? 'POST' : 'GET',
        headers: {
          Authorization: 'Bearer ' + token,
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
        body: body ? JSON.stringify(body) : undefined,
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) {
        throw new Error(data.error || data.message || 'No se pudo completar la operación');
      }
      return data;
    }

    listConversations() {
      return this.request('');
    }

    getOptions() {
      return this.request('/options');
    }

    getConversation(id) {
      return this.request('/' + encodeURIComponent(id));
    }

    sendAction(id, payload) {
      return this.request('/' + encodeURIComponent(id), payload);
    }

    simulateIncoming(phone, body) {
      return this.request('/simulate', { phone, body });
    }
  }

  return WhatsAppInboxService;
});
