/*!
 * NIBWOZ Media Cleanup — runs scan, quarantine and release steps by AJAX until each job ends.
 * Strings arrive translated in nwzmcAdmin (wp_localize_script).
 */
(function () {
	'use strict';

	var root = document.querySelector('.nwz-ui.nwzmc');
	var cfg = window.nwzmcAdmin;
	if (!root || !cfg) {
		return;
	}
	var t = cfg.i18n;
	var live = root.querySelector('[data-nwzmc-live]');
	var number = new Intl.NumberFormat(document.documentElement.lang || undefined);

	function format(text, values) {
		var i = 0;
		return text.replace(/%(\d+\$)?s/g, function (match, position) {
			var index = position ? parseInt(position, 10) - 1 : i++;
			return values[index];
		});
	}

	function bytes(value) {
		var units = ['B', 'KB', 'MB', 'GB', 'TB'];
		var u = 0;
		while (value >= 1024 && u < units.length - 1) {
			value /= 1024;
			u++;
		}
		return number.format(Math.round(value * 10) / 10) + ' ' + units[u];
	}

	function say(message, tone) {
		if (live) {
			live.textContent = message;
			live.classList.toggle('is-error', tone === 'error');
			if (tone === 'error') {
				live.scrollIntoView({ block: 'nearest' });
			}
		}
	}

	function busy(button, on) {
		if (!button) {
			return;
		}
		button.classList.toggle('is-busy', on);
		if (on) {
			button.setAttribute('aria-busy', 'true');
		} else {
			button.removeAttribute('aria-busy');
		}
	}

	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg.nonce);
		Object.keys(data).forEach(function (key) {
			var value = data[key];
			if (Array.isArray(value)) {
				value.forEach(function (item) { body.append(key + '[]', item); });
			} else {
				body.append(key, value);
			}
		});
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (response) {
			return response.json().catch(function () { return { success: false }; });
		});
	}

	/* Calls one endpoint until the server says the job is done. A busy lock waits and retries. */
	function loop(action, data, onStep) {
		return post(action, data).then(function (reply) {
			if (!reply || !reply.success) {
				throw new Error(reply && reply.data && reply.data.message ? reply.data.message : t.failed);
			}
			if (reply.data.busy) {
				say(t.busy);
				return new Promise(function (resolve) { setTimeout(resolve, 2000); }).then(function () {
					return loop(action, data, onStep);
				});
			}
			var next = onStep(reply.data) || data;
			return reply.data.done ? reply.data : loop(action, next, onStep);
		});
	}

	function go(url, params) {
		var target = new URL(url, window.location.href);
		Object.keys(params).forEach(function (key) { target.searchParams.set(key, params[key]); });
		window.location.assign(target.toString());
	}

	/* Scan */
	var track = root.querySelector('[data-nwzmc-track]');
	var status = root.querySelector('[data-nwzmc-status]');
	var counts = root.querySelector('[data-nwzmc-counts]');
	var stop = root.querySelector('[data-nwzmc-scan="stop"]');
	var stopping = false;

	function paint(data) {
		if (track) {
			track.setAttribute('aria-valuenow', data.percent);
			track.firstElementChild.style.width = data.percent + '%';
		}
		if (status) {
			status.textContent = data.phase && t.phases[data.phase] ? t.phases[data.phase] : (data.state === 'done' ? t.scanDone : status.textContent);
		}
		if (counts && data.stats) {
			counts.textContent = data.phase === 'files' || data.state === 'done'
				? format(t.scanProgress, [number.format(data.stats.files), number.format(data.stats.orphans)])
				: format(t.rowsProgress, [number.format(data.stats.attachments + data.stats.rows)]);
		}
		var reached = false;
		root.querySelectorAll('[data-nwzmc-phases] li').forEach(function (item) {
			if (item.getAttribute('data-phase') === data.phase) {
				reached = true;
			}
			var ok = data.state === 'done' || !reached;
			item.classList.toggle('is-ok', ok);
			item.classList.toggle('is-pending', !ok);
			var icon = item.querySelector('.dashicons');
			if (icon) {
				icon.classList.toggle('dashicons-yes-alt', ok);
				icon.classList.toggle('dashicons-marker', !ok);
			}
		});
	}

	root.querySelectorAll('[data-nwzmc-scan="start"], [data-nwzmc-scan="step"]').forEach(function (button) {
		button.addEventListener('click', function () {
			var op = button.getAttribute('data-nwzmc-scan');
			stopping = false;
			busy(button, true);
			button.disabled = true;
			if (stop) {
				stop.hidden = false;
			}
			loop('nwzmc_scan', { op: op }, function (data) {
				paint(data);
				return { op: stopping ? 'stop' : 'step' };
			}).then(function (data) {
				if (data.state === 'done') {
					go(cfg.urls.results, { nwzmc_notice: 'scanned' });
					return;
				}
				busy(button, false);
				button.disabled = false;
				say(t.scanStopped);
				window.location.reload();
			}).catch(function (error) {
				busy(button, false);
				button.disabled = false;
				say(error.message, 'error');
			});
		});
	});

	if (stop) {
		stop.addEventListener('click', function () {
			busy(stop, true);
			if (root.querySelector('[data-nwzmc-scan].is-busy:not([data-nwzmc-scan="stop"])')) {
				stopping = true; /* The running loop sends "stop" on its next request. */
				return;
			}
			loop('nwzmc_scan', { op: 'stop' }, function () {}).then(function () { window.location.reload(); }).catch(function (error) {
				busy(stop, false);
				say(error.message, 'error');
			});
		});
	}

	/* Thumbnails: recreate or fix records, step by step */
	var tTrack = root.querySelector('[data-nwzmc-ttrack]');
	var tStatus = root.querySelector('[data-nwzmc-tstatus]');
	var tCounts = root.querySelector('[data-nwzmc-tcounts]');
	var tStop = root.querySelector('[data-nwzmc-thumbs="stop"]');
	var deleteOld = root.querySelector('#nwzmc-delete-old');
	var tStopping = false;

	function thumbsPaint(data) {
		var percent = data.total ? Math.min(100, Math.floor(100 * data.count / data.total)) : 100;
		if (tTrack) {
			tTrack.setAttribute('aria-valuenow', percent);
			tTrack.firstElementChild.style.width = percent + '%';
		}
		if (tCounts) {
			tCounts.textContent = format(t.thumbsProgress, [number.format(data.count), number.format(data.total)]);
		}
	}

	/* Size blocks: one box marks or clears every switch of the block; it shows a mixed state when they differ. */
	root.querySelectorAll('[data-nwzmc-block]').forEach(function (block) {
		var all = block.querySelector('[data-nwzmc-block-all]');
		var switches = block.querySelectorAll('.nwzmc-sizes input[type="checkbox"]');
		if (!all) {
			return;
		}
		function sync() {
			var on = Array.prototype.filter.call(switches, function (box) { return box.checked; }).length;
			all.checked = on === switches.length;
			all.indeterminate = on > 0 && on < switches.length;
		}
		all.addEventListener('change', function () {
			switches.forEach(function (box) {
				if (box.checked !== all.checked) {
					box.checked = all.checked;
					box.dispatchEvent(new Event('change', { bubbles: true }));
				}
			});
		});
		switches.forEach(function (box) { box.addEventListener('change', sync); });
		sync();
	});

	/* One loop per thread; each thread works on its own share of the images. */
	function thumbsRun(workers) {
		var threads = [];
		for (var k = 0; k < workers; k++) {
			threads.push(loop('nwzmc_thumbs', { op: 'step', worker: k }, function (data) {
				thumbsPaint(data);
				return { op: tStopping ? 'stop' : 'step', worker: this.worker };
			}.bind({ worker: k })));
		}
		return Promise.all(threads);
	}

	root.querySelectorAll('[data-nwzmc-thumbs]:not([data-nwzmc-thumbs="stop"])').forEach(function (button) {
		button.addEventListener('click', function () {
			var op = button.getAttribute('data-nwzmc-thumbs');
			var input = root.querySelector('#nwzmc-workers');
			var workers = Math.max(1, Math.min(4, parseInt(input && input.value, 10) || 1));
			tStopping = false;
			busy(button, true);
			root.querySelectorAll('[data-nwzmc-thumbs]').forEach(function (other) { other.disabled = other !== tStop; });
			if (tStop) {
				tStop.hidden = false;
			}
			var begin = op === 'step'
				? Promise.resolve({ workers: parseInt(button.getAttribute('data-workers'), 10) || workers })
				: post('nwzmc_thumbs', { op: op, workers: workers, delete_old: deleteOld && deleteOld.checked ? 1 : 0 }).then(function (reply) {
					if (!reply || !reply.success || reply.data.busy) {
						throw new Error(reply && reply.data && reply.data.message ? reply.data.message : (reply && reply.data && reply.data.busy ? t.busy : t.failed));
					}
					return reply.data;
				});
			begin.then(function (data) {
				return thumbsRun(data.workers);
			}).then(function () {
				go(cfg.urls.thumbs, { nwzmc_notice: 'thumbs' });
			}).catch(function (error) {
				busy(button, false);
				root.querySelectorAll('[data-nwzmc-thumbs]').forEach(function (other) { other.disabled = false; });
				say(error.message, 'error');
			});
		});
	});

	if (tStop) {
		tStop.addEventListener('click', function () {
			tStopping = true; /* Every running thread sends "stop" on its next request. */
			busy(tStop, true);
			if (tStatus) {
				tStatus.textContent = t.thumbsStopped;
			}
		});
	}

	/* Results: selection and moves to quarantine */
	var all = root.querySelector('[data-nwzmc-all]');
	if (all) {
		all.addEventListener('change', function () {
			root.querySelectorAll('[data-nwzmc-item]').forEach(function (box) { box.checked = all.checked; });
		});
	}

	root.querySelectorAll('[data-nwzmc-move]').forEach(function (button) {
		button.addEventListener('click', function () {
			var data = { batch: '' };
			if (button.getAttribute('data-nwzmc-move') === 'class') {
				data.class = button.getAttribute('data-class');
			} else {
				data.ids = Array.prototype.map.call(root.querySelectorAll('[data-nwzmc-item]:checked'), function (box) { return box.value; });
				if (!data.ids.length) {
					say(t.nothing, 'error');
					return;
				}
			}
			if (button.hasAttribute('data-nwzmc-confirm') && !window.confirm(button.getAttribute('data-nwzmc-confirm'))) {
				return;
			}
			var moved = 0;
			var size = 0;
			busy(button, true);
			loop('nwzmc_move', data, function (step) {
				moved += step.moved;
				size += step.bytes;
				say(format(t.moveProgress, [number.format(moved), bytes(size)]));
				data.batch = step.batch;
				return data;
			}).then(function () {
				go(cfg.urls.quarantine, { nwzmc_notice: 'moved', nwzmc_count: moved, nwzmc_bytes: size });
			}).catch(function (error) {
				busy(button, false);
				say(error.message, 'error');
			});
		});
	});

	/* Quarantine: restore or delete a batch */
	root.querySelectorAll('[data-nwzmc-release]').forEach(function (button) {
		button.addEventListener('click', function () {
			var operation = button.getAttribute('data-nwzmc-release');
			var card = button.closest('.nwz-card');
			var check = card ? card.querySelector('[data-nwzmc-confirm-check]') : null;
			if (operation === 'delete' && check && !check.checked) {
				say(t.confirmCheck, 'error');
				check.focus();
				return;
			}
			if (button.hasAttribute('data-nwzmc-confirm') && !window.confirm(button.getAttribute('data-nwzmc-confirm'))) {
				return;
			}
			var total = 0;
			var size = 0;
			busy(button, true);
			loop('nwzmc_release', { batch: button.getAttribute('data-batch'), operation: operation }, function (step) {
				total += step.count;
				size += step.bytes;
				say(format(t.releaseProgress, [number.format(total)]));
			}).then(function () {
				go(cfg.urls.quarantine, { nwzmc_notice: operation === 'delete' ? 'deleted' : 'restored', nwzmc_count: total, nwzmc_bytes: size });
			}).catch(function (error) {
				busy(button, false);
				say(error.message, 'error');
			});
		});
	});

}());
