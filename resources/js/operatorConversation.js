export function operatorConversation() {
    return {
        busy: false, started: false, pending: null, query: '', error: '', turns: [],
        async send(form) {
            if (this.busy) return;
            if (!this.pending) {
                const values = Object.fromEntries(new FormData(form));
                delete values._token;
                this.pending = {key: Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join(''), body: JSON.stringify({...values, query: this.query})};
            }
            this.busy = true;
            this.error = '';
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': form.elements._token.value, 'Idempotency-Key': this.pending.key},
                    body: this.pending.body,
                });
                const data = await response.json();
                if (response.status === 202) {
                    this.error = 'Сообщение обрабатывается. Проверьте отправку через несколько секунд.';
                } else if (response.ok) {
                    this.turns.push({query: this.query, reply: data.output.reply});
                    this.query = '';
                    this.started = true;
                    this.pending = null;
                } else {
                    this.error = data.step?.error || data.message || 'Не удалось обработать сообщение.';
                    if (response.status < 500) this.pending = null;
                }
            } catch {
                this.error = 'Ответ не получен. Проверьте отправку повторно.';
            } finally {
                this.busy = false;
            }
        },
    };
}
