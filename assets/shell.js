/**
 * Agent-Served Site — browser shell.
 *
 * Drives the whole site from a single agents/chat endpoint: every user event
 * (load, click, submit, live typing) is sent to the agent, which returns the
 * full HTML for the next page. We render that into a sandboxed iframe and
 * re-wire the event listeners so the loop continues. Session continuity is
 * carried by the session_id the server returns.
 */
(function () {
	'use strict';

	var cfg = window.ASS_CONFIG || {};
	var frame = document.getElementById('ass-frame');
	var statusEl = document.getElementById('ass-status');
	var statusText = document.getElementById('ass-status-text');
	var sessionId = null;
	var busy = false;

	function showStatus(text) {
		statusText.textContent = text || 'Generando…';
		statusEl.hidden = false;
	}

	function hideStatus() {
		statusEl.hidden = true;
	}

	function sendEvent(payload) {
		if (busy) {
			return;
		}
		busy = true;
		showStatus(payload.event === 'load' ? 'Construyendo el sitio…' : 'Generando…');

		var headers = { 'Content-Type': 'application/json' };
		if (cfg.nonce) {
			headers['X-WP-Nonce'] = cfg.nonce;
		}

		fetch(cfg.endpoint, {
			method: 'POST',
			headers: headers,
			credentials: 'same-origin',
			body: JSON.stringify({
				agent: cfg.agent,
				message: JSON.stringify(payload),
				session_id: sessionId,
				client_context: { spec_type: cfg.specType || null }
			})
		})
			.then(function (r) {
				return r.json().then(function (body) {
					return { ok: r.ok, body: body };
				});
			})
			.then(function (res) {
				busy = false;
				hideStatus();
				if (!res.ok) {
					renderError(res.body);
					return;
				}
				if (res.body && res.body.session_id) {
					sessionId = res.body.session_id;
				}
				renderHtml((res.body && res.body.reply) || '');
			})
			.catch(function (e) {
				busy = false;
				hideStatus();
				renderError({ message: String(e) });
			});
	}

	function renderHtml(bodyHtml) {
		var doc =
			'<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">' +
			'<meta name="viewport" content="width=device-width, initial-scale=1"></head><body>' +
			bodyHtml +
			'</body></html>';
		var idoc = frame.contentDocument || frame.contentWindow.document;
		idoc.open();
		idoc.write(doc);
		idoc.close();
		wireEvents(idoc);
	}

	function renderError(body) {
		var msg = (body && (body.message || body.code)) ? (body.message || body.code) : 'Error desconocido';
		renderHtml(
			'<div style="font-family:system-ui;padding:2.5rem;max-width:620px;margin:0 auto;color:#1b3a4b">' +
			'<h1 style="color:#e76f51">Algo salió mal</h1>' +
			'<p>El agente no pudo renderizar esta página.</p>' +
			'<pre style="white-space:pre-wrap;background:#f3ece0;padding:1rem;border-radius:8px">' +
			escapeHtml(msg) +
			'</pre></div>'
		);
	}

	function escapeHtml(s) {
		return String(s).replace(/[&<>"]/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
		});
	}

	function closestAction(el, root) {
		while (el && el !== root) {
			if (el.getAttribute && (el.hasAttribute('data-agent-action') || el.tagName === 'A')) {
				return el;
			}
			el = el.parentNode;
		}
		return null;
	}

	function collectData(el, payload) {
		var data = {};
		if (el.attributes) {
			for (var i = 0; i < el.attributes.length; i++) {
				var a = el.attributes[i];
				if (a.name.indexOf('data-') === 0 && a.name !== 'data-agent-action' && a.name !== 'data-route') {
					data[a.name.slice(5)] = a.value;
				}
			}
		}
		if (Object.keys(data).length) {
			payload.data = data;
		}
	}

	function wireEvents(idoc) {
		idoc.addEventListener('click', function (e) {
			var el = closestAction(e.target, idoc);
			if (!el) {
				return;
			}
			e.preventDefault();
			var payload = {
				event: 'click',
				action: el.getAttribute('data-agent-action') || 'navigate',
				route: el.getAttribute('data-route') || el.getAttribute('href') || null,
				target: (el.textContent || '').trim().slice(0, 80)
			};
			collectData(el, payload);
			sendEvent(payload);
		}, true);

		idoc.addEventListener('submit', function (e) {
			var form = e.target;
			if (!form || form.tagName !== 'FORM') {
				return;
			}
			e.preventDefault();
			var fields = {};
			Array.prototype.forEach.call(form.elements, function (f) {
				if (f.name) {
					fields[f.name] = f.value;
				}
			});
			sendEvent({
				event: 'submit',
				action: form.getAttribute('data-agent-action') || 'submit',
				route: form.getAttribute('data-route') || null,
				form: fields
			});
		}, true);

		var typingTimer = null;
		idoc.addEventListener('input', function (e) {
			var el = e.target;
			if (!el || !el.hasAttribute || !el.hasAttribute('data-agent-live')) {
				return;
			}
			clearTimeout(typingTimer);
			var name = el.getAttribute('name') || null;
			var value = el.value;
			var action = el.getAttribute('data-agent-action') || 'type';
			typingTimer = setTimeout(function () {
				sendEvent({ event: 'input', action: action, field: name, value: value });
			}, 700);
		}, true);
	}

	// Site-type switcher: changing it reloads with ?type=<slug>, which starts a
	// fresh session rendered from the chosen spec.
	var typeSelect = document.getElementById('ass-type');
	if (typeSelect) {
		typeSelect.addEventListener('change', function () {
			var url = new URL(window.location.href);
			url.searchParams.set('served', '1');
			url.searchParams.set('type', typeSelect.value);
			window.location.href = url.toString();
		});
	}

	// Kick off the first render.
	sendEvent({ event: 'load', route: '/' });
})();
