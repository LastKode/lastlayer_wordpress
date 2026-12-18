/* LastLayer AI — WordPress Admin Controller (Zero native browser dialogs) */
(function () {
  'use strict';

  var cfg = window.LastLayerAIAdmin || {};
  var toastTimer = null;

  function showToast(msg, isError) {
    var el = document.getElementById('llaiToast');
    if (!el) return;
    el.textContent = msg;
    el.className = 'llai-toast' + (isError ? ' is-err' : '');
    el.hidden = false;
    if (toastTimer) clearTimeout(toastTimer);
    toastTimer = setTimeout(function () {
      el.hidden = true;
    }, 4600);
  }

  function postAjax(action, fields) {
    var fd = new FormData();
    fd.append('action', action);
    fd.append('nonce', cfg.nonce || '');
    Object.keys(fields || {}).forEach(function (k) {
      var val = fields[k];
      if (Array.isArray(val)) {
        val.forEach(function (item) {
          fd.append(k + '[]', item);
        });
      } else if (typeof val === 'boolean') {
        if (val) fd.append(k, '1');
      } else if (val !== undefined && val !== null) {
        fd.append(k, String(val));
      }
    });

    return fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: fd
    }).then(function (r) {
      return r.json();
    });
  }

  function resolveThumbUrl(thumb) {
    if (!thumb) return '';
    if (thumb.indexOf('http://') === 0 || thumb.indexOf('https://') === 0) return thumb;
    return (cfg.apiBase || 'https://sys.lastlayer.dev') + thumb;
  }

  function renderRemoteStatus(status) {
    if (!status || !status.ok) return;

    if (status.user) {
      var lbl = document.getElementById('llaiAccountLabel');
      var meta = document.getElementById('llaiAccountMeta');
      if (lbl) {
        lbl.textContent = '@' + (status.user.username || 'user') + (status.user.email ? ' (' + status.user.email + ')' : '');
      }
      if (meta) {
        var tier = (status.user.subscription_tier || 'free').toUpperCase();
        var creds = typeof status.user.credits_balance === 'number' ? status.user.credits_balance.toFixed(2) : status.user.credits_balance;
        meta.textContent = 'Plan: ' + tier + ' · Credits Balance: ' + creds;
      }
    }

    // Populate Frontier Models dropdown
    var fmSel = document.getElementById('llaiFrontierModel');
    if (fmSel && Array.isArray(status.frontier_models) && status.frontier_models.length) {
      var curFm = fmSel.getAttribute('data-selected') || fmSel.value || 'deepseek-v4.1-flash';
      fmSel.innerHTML = '';
      status.frontier_models.forEach(function (m) {
        var opt = document.createElement('option');
        opt.value = m.slug;
        opt.textContent = m.name + ' (Tier ' + (m.tier || 1) + ')';
        if (m.slug === curFm) opt.selected = true;
        fmSel.appendChild(opt);
      });
    }

    // Populate Cognitive Layers dropdown
    var laySel = document.getElementById('llaiLayerSelect');
    if (laySel && Array.isArray(status.layers)) {
      var curLay = laySel.getAttribute('data-selected') || laySel.value || '';
      laySel.innerHTML = '';
      var createOpt = document.createElement('option');
      createOpt.value = '';
      createOpt.textContent = '+ Create New Quick-Mode (RAG) Layer Automatically';
      laySel.appendChild(createOpt);

      status.layers.forEach(function (l) {
        var opt = document.createElement('option');
        opt.value = l.id;
        var modeTag = (l.layer_mode || 'nn').toUpperCase();
        opt.textContent = l.name + ' [' + modeTag + ' · ' + (l.rag_file_count || 0) + ' docs]';
        if (l.id === curLay) opt.selected = true;
        laySel.appendChild(opt);
      });
    }

    // Render 8 Default Stock Avatars + Custom Avatars Grid
    var grid = document.getElementById('llaiAvatarGrid');
    var hidInput = document.getElementById('llaiAvatarId');
    if (grid && hidInput) {
      var avatars = [];
      if (Array.isArray(status.stock_avatars)) {
        avatars = avatars.concat(status.stock_avatars);
      }
      if (Array.isArray(status.custom_avatars)) {
        status.custom_avatars.forEach(function (ca) {
          if (!avatars.some(function (x) { return x.id === ca.id; })) {
            avatars.push(ca);
          }
        });
      }

      if (!avatars.length) {
        grid.innerHTML = '<div class="llai-muted">No 3D Avatars returned from catalog.</div>';
      } else {
        var selectedId = hidInput.value || avatars[0].id;
        if (!avatars.some(function (a) { return a.id === selectedId; })) {
          selectedId = avatars[0].id;
          hidInput.value = selectedId;
        }
        grid.innerHTML = '';
        avatars.forEach(function (av) {
          var card = document.createElement('div');
          card.className = 'llai-avatar-card' + (av.id === selectedId ? ' is-selected' : '');
          card.setAttribute('data-avatar-id', av.id);

          var img = document.createElement('img');
          img.className = 'llai-avatar-thumb';
          img.src = resolveThumbUrl(av.thumb);
          img.alt = av.name || '3D Avatar';

          var nm = document.createElement('div');
          nm.className = 'llai-avatar-name';
          nm.textContent = av.name || av.id;

          var rl = document.createElement('div');
          rl.className = 'llai-avatar-role';
          rl.textContent = av.role || 'AI Specialist';

          var tags = document.createElement('div');
          tags.className = 'llai-avatar-tags';

          var gTag = document.createElement('span');
          gTag.className = 'llai-avatar-tag';
          gTag.textContent = av.gender === 'female' ? 'Female' : 'Male';
          tags.appendChild(gTag);

          var sTag = document.createElement('span');
          sTag.className = 'llai-avatar-tag' + (av.is_stock ? ' is-stock' : '');
          sTag.textContent = av.is_stock ? 'Default Stock' : (av.is_custom ? 'Custom 3D' : 'Preset');
          tags.appendChild(sTag);

          card.appendChild(img);
          card.appendChild(nm);
          card.appendChild(rl);
          card.appendChild(tags);

          card.addEventListener('click', function () {
            hidInput.value = av.id;
            Array.prototype.forEach.call(grid.querySelectorAll('.llai-avatar-card'), function (c) {
              c.classList.toggle('is-selected', c.getAttribute('data-avatar-id') === av.id);
            });
          });

          grid.appendChild(card);
        });
      }
    }
  }

  function collectSettingsPayload() {
    var pts = [];
    Array.prototype.forEach.call(document.querySelectorAll('.llai-pt-checkbox:checked'), function (cb) {
      pts.push(cb.value);
    });
    var wooEl = document.getElementById('llaiWooTools');
    var wooEnabled = wooEl ? (wooEl.type === 'checkbox' ? wooEl.checked : wooEl.value === '1') : false;

    return {
      widget_enabled: Boolean(document.getElementById('llaiWidgetEnabled')?.checked),
      widget_visibility: document.getElementById('llaiWidgetVisibility')?.value || 'all',
      hide_on_checkout: Boolean(document.getElementById('llaiHideCheckout')?.checked),
      role_preset: document.getElementById('llaiRolePreset')?.value || 'sales_and_support',
      widget_mode: document.getElementById('llaiWidgetMode')?.value || 'both_chat_first',
      avatar_id: document.getElementById('llaiAvatarId')?.value || 'lam_stock_clara',
      bot_name: document.getElementById('llaiBotName')?.value || '',
      launcher_label: document.getElementById('llaiLauncherLabel')?.value || '',
      accent_color: document.getElementById('llaiAccentColor')?.value || '#2563eb',
      position: document.getElementById('llaiPosition')?.value || 'bottom-right',
      welcome_message: document.getElementById('llaiWelcomeMessage')?.value || '',
      custom_instructions: document.getElementById('llaiCustomInstructions')?.value || '',
      frontier_model: document.getElementById('llaiFrontierModel')?.value || 'deepseek-v4.1-flash',
      collect_email: Boolean(document.getElementById('llaiCollectEmail')?.checked),
      speak_greeting: Boolean(document.getElementById('llaiSpeakGreeting')?.checked),
      pass_logged_in_user: Boolean(document.getElementById('llaiPassUser')?.checked),
      layer_id: document.getElementById('llaiLayerSelect')?.value || '',
      sync_post_types: pts,
      excluded_ids: document.getElementById('llaiExcludedIds')?.value || '',
      auto_sync_on_save: Boolean(document.getElementById('llaiAutoSync')?.checked),
      woocommerce_tools: wooEnabled
    };
  }

  async function runChunkedContentSync() {
    var progWrap = document.getElementById('llaiProgressWrap');
    var progFill = document.getElementById('llaiProgressFill');
    var progText = document.getElementById('llaiProgressText');
    progWrap.hidden = false;
    progFill.style.width = '5%';
    progText.textContent = 'Scanning eligible WordPress pages, posts & WooCommerce products...';

    var prep = await postAjax('lastlayer_ai_prepare_sync', {});
    if (!prep || !prep.success) {
      throw new Error((prep && prep.data && prep.data.message) || 'Failed preparing content list.');
    }

    var allIds = prep.data.post_ids || [];
    var total = allIds.length;
    if (!total) {
      progFill.style.width = '100%';
      progText.textContent = 'No published items matched your selected content types.';
      return;
    }

    var batchSize = 20;
    var done = 0;
    var latestStats = null;

    for (var i = 0; i < total; i += batchSize) {
      var slice = allIds.slice(i, i + batchSize);
      progText.textContent = 'Indexing items ' + (i + 1) + '–' + Math.min(total, i + slice.length) + ' of ' + total + ' into ChromaDB RAG...';
      var bRes = await postAjax('lastlayer_ai_sync_batch', {
        post_ids: slice,
        clear_existing: i === 0
      });
      if (!bRes || !bRes.success) {
        throw new Error((bRes && bRes.data && bRes.data.message) || 'Failed indexing content batch.');
      }
      done += slice.length;
      latestStats = bRes.data;
      progFill.style.width = Math.min(100, Math.round((done / total) * 100)) + '%';
    }

    if (latestStats) {
      var badge = document.getElementById('llaiRagStatsBadge');
      if (badge) {
        badge.textContent = (latestStats.rag_file_count || 0) + ' Docs · ' + (latestStats.rag_chunk_count || 0) + ' RAG Chunks';
      }
      var syncLbl = document.getElementById('llaiLastSyncLabel');
      if (syncLbl && latestStats.last_sync_at) {
        syncLbl.textContent = 'Last synced: ' + latestStats.last_sync_at;
      }
      progText.textContent = 'Sync complete! Indexed ' + (latestStats.rag_file_count || 0) + ' documents (' + (latestStats.rag_chunk_count || 0) + ' ChromaDB RAG chunks).';
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    if (cfg.remoteStatus && cfg.remoteStatus.ok) {
      renderRemoteStatus(cfg.remoteStatus);
    } else if (cfg.statusError) {
      showToast(cfg.statusError, true);
    }

    // 1-Click Connect
    var oneClickBtn = document.getElementById('llaiOneClickBtn');
    if (oneClickBtn) {
      oneClickBtn.addEventListener('click', function () {
        oneClickBtn.disabled = true;
        oneClickBtn.textContent = 'Redirecting to LastLayer...';
        postAjax('lastlayer_ai_get_connect_url', {})
          .then(function (res) {
            if (res && res.success && res.data && res.data.connect_url) {
              window.location.href = res.data.connect_url;
            } else {
              oneClickBtn.disabled = false;
              oneClickBtn.textContent = 'Connect with LastLayer (1-Click)';
              showToast((res && res.data && res.data.message) || 'Could not start 1-Click Connect.', true);
            }
          })
          .catch(function () {
            oneClickBtn.disabled = false;
            oneClickBtn.textContent = 'Connect with LastLayer (1-Click)';
            showToast('Network error starting 1-Click Connect.', true);
          });
      });
    }

    // Manual API Key Save
    var saveKeyBtn = document.getElementById('llaiSaveKeyBtn');
    if (saveKeyBtn) {
      saveKeyBtn.addEventListener('click', function () {
        var keyInp = document.getElementById('llaiApiKeyInput');
        var val = (keyInp && keyInp.value || '').trim();
        if (!val) {
          showToast('Please paste your LastLayer API key (lls-live_...).', true);
          return;
        }
        saveKeyBtn.disabled = true;
        saveKeyBtn.textContent = 'Verifying...';
        postAjax('lastlayer_ai_save_api_key', { api_key: val })
          .then(function (res) {
            saveKeyBtn.disabled = false;
            saveKeyBtn.textContent = 'Verify & Save Key';
            if (!res || !res.success) {
              showToast((res && res.data && res.data.message) || 'Invalid API key.', true);
              return;
            }
            document.getElementById('llaiConnectPanel').hidden = true;
            document.getElementById('llaiConnectedPanel').hidden = false;
            var badge = document.getElementById('llaiConnBadge');
            if (badge) {
              badge.className = 'llai-status-badge is-ok';
              badge.textContent = 'Connected';
            }
            if (res.data.status) {
              renderRemoteStatus(res.data.status);
            }
            showToast('Connected to LastLayer!');
          })
          .catch(function () {
            saveKeyBtn.disabled = false;
            saveKeyBtn.textContent = 'Verify & Save Key';
            showToast('Network error verifying API key.', true);
          });
      });
    }

    // Disconnect
    var discBtn = document.getElementById('llaiDisconnectBtn');
    if (discBtn) {
      discBtn.addEventListener('click', function () {
        discBtn.disabled = true;
        postAjax('lastlayer_ai_disconnect', {}).then(function () {
          window.location.reload();
        });
      });
    }

    // Save + Provision (+ Optional Full Sync)
    async function handleSave(doSync) {
      var syncBtn = document.getElementById('llaiSaveAndSyncBtn');
      var saveBtn = document.getElementById('llaiSaveOnlyBtn');
      if (syncBtn) syncBtn.disabled = true;
      if (saveBtn) saveBtn.disabled = true;

      try {
        var payload = collectSettingsPayload();
        var provRes = await postAjax('lastlayer_ai_save_and_provision', payload);
        if (!provRes || !provRes.success) {
          throw new Error((provRes && provRes.data && provRes.data.message) || 'Failed provisioning LastLayer App.');
        }

        if (provRes.data.provision && provRes.data.provision.layer_id) {
          var laySel = document.getElementById('llaiLayerSelect');
          if (laySel && !laySel.value) {
            var opt = document.createElement('option');
            opt.value = provRes.data.provision.layer_id;
            opt.textContent = provRes.data.provision.layer_full_name || provRes.data.provision.layer_id;
            opt.selected = true;
            laySel.appendChild(opt);
          }
        }

        if (doSync) {
          await runChunkedContentSync();
          showToast('Widget provisioned & WordPress/WooCommerce content synced to RAG!');
        } else {
          showToast('Widget settings saved & updated on LastLayer!');
        }
      } catch (err) {
        showToast(err.message || 'An unexpected error occurred.', true);
      } finally {
        if (syncBtn) syncBtn.disabled = false;
        if (saveBtn) saveBtn.disabled = false;
      }
    }

    var syncMainBtn = document.getElementById('llaiSaveAndSyncBtn');
    if (syncMainBtn) {
      syncMainBtn.addEventListener('click', function () { handleSave(true); });
    }
    var saveOnlyBtn = document.getElementById('llaiSaveOnlyBtn');
    if (saveOnlyBtn) {
      saveOnlyBtn.addEventListener('click', function () { handleSave(false); });
    }
  });
})();
