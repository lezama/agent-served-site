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
	var specs = cfg.specs || {};
	var frame = document.getElementById('ass-frame');
	var statusEl = document.getElementById('ass-status');
	var statusText = document.getElementById('ass-status-text');
	var sessionId = null;
	var busy = false;
	var hasRendered = false;
	// The active spec markdown — this IS the site. Seeded from the selected preset.
	var specText = (specs[cfg.specType] && specs[cfg.specType].text) || '';

	function showStatus(text) {
		statusText.textContent = text || 'Loading…';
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
		showStatus('Loading…');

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
				client_context: { spec_type: cfg.specType || null, spec_text: specText || null }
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
				hasRendered = true;
			})
			.catch(function (e) {
				busy = false;
				hideStatus();
				renderError({ message: String(e) });
			});
	}

	function renderHtml(bodyHtml) {
		var doc =
			'<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">' +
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
			'<h1 style="color:#e76f51">Something went wrong</h1>' +
			'<p>The agent could not render this page.</p>' +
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

	// ─── Spec editor modal ───────────────────────────────────────────
	var modal = document.getElementById('ass-modal');
	var specInput = document.getElementById('ass-spec');
	var chips = document.getElementById('ass-presets');
	var editBtn = document.getElementById('ass-edit');
	var buildBtn = document.getElementById('ass-build');
	var closeBtn = document.getElementById('ass-close');

	// Build a chip per preset (skip the empty "custom" placeholder).
	Object.keys(specs).forEach(function (slug) {
		var spec = specs[slug];
		if (!spec || (slug === 'custom' && !spec.text)) {
			return;
		}
		var chip = document.createElement('button');
		chip.type = 'button';
		chip.className = 'ass-chip';
		chip.textContent = spec.label || slug;
		chip.addEventListener('click', function () {
			specInput.value = spec.text || '';
			cfg.specType = slug;
			specInput.focus();
		});
		chips.appendChild(chip);
	});

	function openModal() {
		specInput.value = specText;
		modal.hidden = false;
		specInput.focus();
	}

	function closeModal() {
		modal.hidden = true;
	}

	function buildFromEditor() {
		specText = specInput.value;
		closeModal();
		sessionId = null; // New spec → fresh session.
		sendEvent({ event: 'load', route: '/' });
	}

	editBtn.addEventListener('click', openModal);
	buildBtn.addEventListener('click', buildFromEditor);
	closeBtn.addEventListener('click', function () {
		// On the very first open there's nothing rendered yet — closing builds the
		// current spec so the visitor never lands on a blank page.
		if (hasRendered) {
			closeModal();
		} else {
			buildFromEditor();
		}
	});

	// Open the editor on entry: the spec is the first thing the visitor sees.
	openModal();
})();
