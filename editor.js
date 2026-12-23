(function (global, factory) {
	typeof exports === 'object' && typeof module !== 'undefined' ? factory(require('substance'), require('substance-texture')) :
		typeof define === 'function' && define.amd ? define(['substance', 'substance-texture'], factory) :
			(factory(global.substance, global.texture));
}(this, (function (substance, substanceTexture) {
	'use strict';

	/*
	 * Settings of the editor page (templates/editor.tpl): whether the version of the publication is
	 * locked (published or scheduled) and the texts of the notices, in the language of OJS. This script
	 * is loaded in the head of the page: the settings are read once the body exists.
	 */
	var settings = null;

	function getSettings() {
		if (!settings) {
			settings = {isLocked: false, isReadOnly: false, labels: {}};
			try {
				var settingsElement = document.getElementById('ojs-texture-settings');
				if (settingsElement) {
					settings = JSON.parse(settingsElement.textContent);
				}
			} catch (e) {
				console.error(e);
			}
		}
		return settings;
	}

	function label(name, params) {
		var labels = getSettings().labels || {};
		var text = labels[name] || name;
		Object.keys(params || {}).forEach(function (key) {
			text = text.split('{' + key + '}').join(params[key]);
		});
		return text;
	}

	// Labels that Texture uses without defining them (the placeholder of the formula editors showed
	// "enter-formula"). Texture reads its configuration when the editor is mounted, after the page loads.
	substanceTexture.Texture.registerPlugin({
		name: 'ojs',
		configure: function (config) {
			config.addLabel('enter-formula', label('enterFormula'), {force: true});
			config.addLabel('alt-text-label', label('altText'), {force: true});
			config.addLabel('alt-text-placeholder', label('altTextPlaceholder'), {force: true});
			config.addLabel('epigraph-label', label('epigraph'), {force: true});
		},
	});

	/*
	 * Notices above the editor. A notice of type "error" or "warning" stays until it is closed (or
	 * replaced by a newer one); a notice of type "success" disappears after a few seconds.
	 */
	var notices = {
		_container: function () {
			return document.getElementById('ojs-texture-notices');
		},

		show: function (type, text, options) {
			options = options || {};
			var container = this._container();
			if (!container) {
				window.alert(text);
				return;
			}
			if (options.key) {
				this.hide(options.key);
			}
			var notice = document.createElement('div');
			notice.className = 'ojs-texture-notice ojs-texture-notice--' + type;
			notice.setAttribute('role', type === 'success' ? 'status' : 'alert');
			if (options.key) {
				notice.setAttribute('data-key', options.key);
			}
			var message = document.createElement('span');
			message.className = 'ojs-texture-notice__message';
			message.textContent = text;
			notice.appendChild(message);
			if (options.closable !== false) {
				var close = document.createElement('button');
				close.type = 'button';
				close.className = 'ojs-texture-notice__close';
				close.setAttribute('aria-label', label('close'));
				close.title = label('close');
				close.textContent = '×';
				close.addEventListener('click', function () {
					notice.remove();
				});
				notice.appendChild(close);
			}
			container.appendChild(notice);
			if (type === 'success') {
				setTimeout(function () {
					notice.remove();
				}, 4000);
			}
			return notice;
		},

		hide: function (key) {
			var container = this._container();
			if (!container) {
				return;
			}
			container.querySelectorAll('[data-key="' + key + '"]').forEach(function (notice) {
				notice.remove();
			});
		},
	};

	/*
	 * Error with the message to show: the text sent by the server (the plugin answers errors with a
	 * plain text message), or a generic text with the HTTP status (for example, an HTML error page).
	 */
	function responseError(response) {
		return response.text().then(function (text) {
			var contentType = response.headers.get('Content-Type') || '';
			var message = text && contentType.indexOf('text/plain') === 0 ? text.trim() : '';
			var error = new Error(message || label('httpError', {status: response.status}));
			error.status = response.status;
			throw error;
		}, function () {
			var error = new Error(label('httpError', {status: response.status}));
			error.status = response.status;
			throw error;
		});
	}

	function request(method, url, data) {
		return fetch(url, {
			method: method,
			credentials: 'same-origin',
			headers: {'Content-Type': 'application/json'},
			body: JSON.stringify(data),
		}).catch(function () {
			// fetch only rejects when there is no answer (network down, server unreachable)
			var error = new Error(label('networkError'));
			error.isNetworkError = true;
			throw error;
		}).then(function (response) {
			if (!response.ok) {
				return responseError(response);
			}
			return response.text();
		});
	}

	window.addEventListener('load', () => {
		substance.substanceGlobals.DEBUG_RENDERING = substance.platform.devtools;
		setTimeout(() => {
			var storageUrl = document.querySelector('meta[name=jobId]').getAttribute('content');
			var appElement = document.getElementById('ojs-texture-app') || window.document.body;

			if (getSettings().isLocked) {
				notices.show('warning', label('locked'), {key: 'locked', closable: false});
			} else if (getSettings().isReadOnly) {
				notices.show('warning', label('readOnly'), {key: 'locked', closable: false});
			}

			// Verify the document is accessible before mounting the editor
			fetch(storageUrl, {credentials: 'same-origin'}).then(function (response) {
				if (!response.ok) {
					return responseError(response);
				}
				var props = {
					storageType: 'remote',
					storageUrl: storageUrl,
					archiveId: '',
				};
				var app = OJSTextureEditor.mount(props, appElement);
				setTimeout(() => {
					window.app = app;
				}, 500);
			}).catch(function (err) {
				var message = err.status ? err.message : label('networkError');
				notices.show('error', label('loadError', {message: message}), {key: 'load', closable: false});
			});
		});
	});

	// Do not lose the changes that could not be saved (for example, in a locked version) when closing the tab
	window.addEventListener('beforeunload', function (event) {
		var archive = window.app && window.app.state && window.app.state.archive;
		if (archive && archive.hasPendingChanges()) {
			event.preventDefault();
			event.returnValue = '';
		}
	});

	class OJSTextureStorage extends substanceTexture.HttpStorageClient {
		/*
		 * Save the changes: first the new images, then the manuscript, then remove the deleted
		 * images. The requests are sent one after the other and the callback is called once: with
		 * the first error (the changes stay pending in the editor) or when everything was saved.
		 */
		write(archiveId, data, cb) {
			var url = this.apiUrl;
			if (archiveId) {
				url = url + '/' + archiveId;
			}

			function readAsDataUrl(blob) {
				return new Promise(function (resolve, reject) {
					var reader = new FileReader();
					reader.onload = function () {
						resolve(reader.result);
					};
					reader.onerror = function () {
						reject(reader.error);
					};
					reader.readAsDataURL(blob);
				});
			}

			function uploadImages() {
				var uploads = Promise.resolve();
				substance.forEach(data.resources, (record, filePath) => {
					if (record.encoding !== 'blob') {
						return;
					}
					uploads = uploads.then(function () {
						return readAsDataUrl(record.data);
					}).then(function (dataUrl) {
						return request('PUT', url, {
							'media': {
								'id': record.id,
								'fileName': filePath,
								'fileType': record.data.type,
								'originalFileName': record.data.name || filePath,
								'data': dataUrl,
							},
						});
					});
				});
				return uploads;
			}

			function deletedImages() {
				var fileNames = [];
				(data && data.diff || []).forEach(function (diff) {
					var ops = diff && diff.change && diff.change.ops || [];
					ops.forEach(function (op) {
						if (op.type === 'delete' && op.val
							&& (op.val.type === 'graphic' || op.val.type === 'supplementary-file')
							&& op.val.href !== undefined) {
							fileNames.push(op.val.href);
						}
					});
				});
				return fileNames;
			}

			var response;
			uploadImages().then(function () {
				return request('PUT', url, {'archive': data});
			}).then(function (result) {
				response = result;
				var deletions = Promise.resolve();
				deletedImages().forEach(function (fileName) {
					deletions = deletions.then(function () {
						return request('DELETE', url, {'fileName': fileName});
					});
				});
				return deletions;
			}).then(function () {
				cb(null, response);
			}, function (err) {
				cb(err);
			});
		}
	}

	class OJSTextureEditor extends substanceTexture.TextureWebApp {
		_getStorage(storageType) {
			return new OJSTextureStorage(this.props.storageUrl);
		}

		/*
		 * Saving from the toolbar and with Ctrl+S: show whether the changes were saved. When the
		 * server refuses them (locked version, error) its message stays visible and the changes stay
		 * pending in the editor, so the save button is still active.
		 */
		_save(cb) {
			notices.hide('save');
			super._save((err, update) => {
				if (err) {
					notices.show('error', label('saveError', {message: err.message}), {key: 'save'});
				} else {
					notices.show('success', label('saved'), {key: 'save'});
				}
				if (cb) {
					cb(err, update);
				}
			});
		}
	}

})));
