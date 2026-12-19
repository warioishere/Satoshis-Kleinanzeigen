/**
 * Store settings form: AJAX save with toast, media pickers for banner and
 * images, payment-field reset and the payment connection tests.
 */
function skStoreToast(message, type) {
    type = type || 'info';
    var existing = document.querySelector('.dcg-toast[data-toast-id="sk-store"]');
    if (existing && existing.parentNode) existing.parentNode.removeChild(existing);

    var toast = document.createElement('div');
    toast.className = 'dcg-toast dcg-toast--' + type;
    toast.dataset.toastId = 'sk-store';

    var icon = type === 'error' ? 'fa-exclamation-circle' : 'fa-info-circle';
    toast.innerHTML =
        '<i class="fas ' + icon + '"></i>' +
        '<span>' + message + '</span>' +
        '<button class="close-toast" type="button" aria-label="Schlie\u00dfen">&times;</button>';

    document.body.appendChild(toast);

    toast.querySelector('.close-toast').addEventListener('click', function() {
        if (toast.parentNode) toast.parentNode.removeChild(toast);
    });

    setTimeout(function() {
        if (!toast.parentNode) return;
        toast.style.transition = 'opacity 0.3s, transform 0.3s';
        toast.style.opacity = '0';
        toast.style.transform = 'translateX(420px)';
        setTimeout(function() { if (toast.parentNode) toast.parentNode.removeChild(toast); }, 350);
    }, 5000);
}

(function($) {
    var config = window.skStoreForm || {};

    $(function() {
        var savedState = config.addressState;
        if (!savedState || savedState === 'N/A') $('#sk-states-box').hide();
    });

    /**
     * Send the shop change to Nostr with a key we do not hold.
     *
     * The server builds the profile event, the extension signs it, the server
     * sends it to the relays. Runs after the settings are already saved, so a
     * missing extension or a declined signature costs nothing but the update
     * on Nostr.
     */
    function skPublishNostrProfile() {
        if (!config.nostrSign || !window.nostr) { return; }

        $.post(config.ajaxUrl, { action: 'sk_nostr_profile_event', nonce: config.nostrNonce })
            .done(function(res) {
                if (!res || !res.success || !res.data || !res.data.event) { return; }

                skStoreToast(config.nostrSigning, 'info');

                window.nostr.signEvent(res.data.event).then(function(signed) {
                    if (!signed || !signed.sig) { return; }

                    $.post(config.ajaxUrl, {
                        action: 'sk_nostr_publish_profile',
                        nonce: config.nostrNonce,
                        event: JSON.stringify(signed)
                    }).done(function(pub) {
                        skStoreToast(pub && pub.success ? config.nostrSaved : config.nostrFailed,
                            pub && pub.success ? 'info' : 'error');
                    }).fail(function() {
                        skStoreToast(config.nostrFailed, 'error');
                    });
                }).catch(function() {
                    // Signature declined in the extension: the shop is saved,
                    // Nostr simply stays as it was.
                    skStoreToast(config.nostrFailed, 'error');
                });
            });
    }

    // Save via AJAX
    $('#sk-store-form').on('submit', function(e) {
        e.preventDefault();
        var $form = $(this);
        var $btn  = $form.find('[name="sk_update_store_settings"]');
        var originalVal = $btn.val();
        $btn.prop('disabled', true).val(config.savingLabel);
        $('.sk-store-ajax-msg').remove();
        var data = $form.serialize() + '&action=sk_settings&form_id=store-form';
        $.post(config.ajaxUrl, data)
            .done(function(res) {
                $btn.prop('disabled', false).val(originalVal);
                if (res && res.success) {
                    window.onbeforeunload = null;
                    $form.data('submitted', true);
                    skStoreToast(config.savedMessage, 'info');
                    skPublishNostrProfile();
                } else {
                    var errText = (res && res.data) ? (Array.isArray(res.data) ? res.data.join(', ') : res.data) : 'Fehler beim Speichern.';
                    skStoreToast(errText, 'error');
                }
            })
            .fail(function() {
                $btn.prop('disabled', false).val(originalVal);
            });
    });

    // Banner upload — component rendered by sk_form_media_upload(variant='banner').
    var skBannerFrame;
    $(document).on('click', '.sk-banner-drag', function(e) {
        e.preventDefault();
        var $component = $(this).closest('.sk-banner');
        if (skBannerFrame) { skBannerFrame.open(); return; }
        skBannerFrame = wp.media({ title: config.bannerTitle, button: { text: config.selectLabel }, multiple: false });
        skBannerFrame.on('select', function() {
            var att = skBannerFrame.state().get('selection').first().toJSON();
            $component.find('.sk-file-field').val(att.id);
            $component.find('.sk-banner-img').attr('src', att.url);
            $component.find('.image-wrap').removeClass('sk-hide');
            $component.find('.button-area').addClass('sk-hide');
        });
        skBannerFrame.open();
    });
    $(document).on('click', '.sk-remove-banner-image', function(e) {
        e.preventDefault();
        var $component = $(this).closest('.sk-banner');
        $component.find('.sk-file-field').val('');
        $component.find('.image-wrap').addClass('sk-hide');
        $component.find('.button-area').removeClass('sk-hide');
    });

    // Gravatar / image upload — component rendered by sk_form_media_upload(variant='gravatar').
    // Same pattern works for store profile + SEO OG images.
    var skGravatarFrames = {};
    $(document).on('click', '.sk-gravatar-drag', function(e) {
        e.preventDefault();
        var $component = $(this).closest('.sk-gravatar');
        var key = $component.find('.sk-file-field').attr('name') || 'default';
        if (skGravatarFrames[key]) { skGravatarFrames[key].open(); return; }
        skGravatarFrames[key] = wp.media({ title: config.imageTitle, button: { text: config.selectLabel }, multiple: false });
        skGravatarFrames[key].on('select', function() {
            var att = skGravatarFrames[key].state().get('selection').first().toJSON();
            $component.find('.sk-file-field').val(att.id);
            $component.find('.sk-gravatar-img').attr('src', att.url);
            $component.find('.gravatar-wrap').removeClass('sk-hide');
            $component.find('.gravatar-button-area').addClass('sk-hide');
        });
        skGravatarFrames[key].open();
    });
    $(document).on('click', '.sk-remove-gravatar-image', function(e) {
        e.preventDefault();
        var $component = $(this).closest('.sk-gravatar');
        $component.find('.sk-file-field').val('');
        $component.find('.gravatar-wrap').addClass('sk-hide');
        $component.find('.gravatar-button-area').removeClass('sk-hide');
    });

    // Store gallery — a handful of pictures for the vendor page.
    // The hidden field is the truth; the list is only what you see.
    (function () {
        var $gallery = $('#sk-store-gallery');
        if (!$gallery.length) { return; }

        var $field = $('#sk_store_gallery');
        var max    = parseInt($gallery.data('max'), 10) || 5;
        var frame;

        function ids() {
            return ($field.val() || '').split(',').filter(Boolean);
        }

        function sync() {
            var list = [];
            $gallery.find('.sk-store-gallery__item').each(function () {
                list.push(String($(this).data('attachment-id')));
            });
            $field.val(list.join(','));
            // Nothing left to add once the limit is reached, and no empty
            // strip of nothing before the first picture.
            $gallery.find('.sk-store-gallery__list').toggleClass('sk-hide', list.length === 0);
            $gallery.find('.sk-store-gallery__pick').toggleClass('sk-hide', list.length >= max);
        }

        $gallery.on('click', '.sk-store-gallery__pick', function (e) {
            e.preventDefault();

            if (!window.wp || !wp.media) { return; }

            if (!frame) {
                frame = wp.media({
                    title: config.galleryTitle || config.imageTitle,
                    button: { text: config.selectLabel },
                    library: { type: 'image' },
                    multiple: true
                });

                frame.on('select', function () {
                    var have = ids();

                    frame.state().get('selection').forEach(function (attachment) {
                        var att = attachment.toJSON();

                        if (have.length >= max || have.indexOf(String(att.id)) !== -1) { return; }
                        have.push(String(att.id));

                        var url = att.sizes && att.sizes.medium ? att.sizes.medium.url : att.url;

                        $gallery.find('.sk-store-gallery__list').append(
                            $('<li class="sk-store-gallery__item">')
                                .attr('data-attachment-id', att.id)
                                .append($('<img alt="">').attr('src', url))
                                .append($('<button type="button" class="sk-store-gallery__remove">').text('×'))
                        );
                    });

                    sync();
                });
            }

            frame.open();
        });

        $gallery.on('click', '.sk-store-gallery__remove', function (e) {
            e.preventDefault();
            $(this).closest('.sk-store-gallery__item').remove();
            sync();
        });

        if ($.fn.sortable) {
            $gallery.find('.sk-store-gallery__list').sortable({
                items: '.sk-store-gallery__item',
                cursor: 'move',
                update: sync
            });
        }

        sync();
    })();

    // Store slug preview
    (function() {
        var input = document.getElementById('store_slug');
        var preview = document.getElementById('store_slug_preview');
        if (input && preview) {
            input.addEventListener('input', function() {
                preview.textContent = input.value.trim().toLowerCase().replace(/\s+/g, '-');
            });
        }
    })();

    /* ── Payment removal: immediate UI cleanup before form submit ── */
    // On clicking "Remove", reset the saved state visually right away so the
    // user doesn't keep seeing "saved — leave empty to keep it" while the
    // AJAX save is still running in the background.
    $(document).on('click', '.sk-payment-remove-link', function(e) {
        e.preventDefault();
        var $link  = $(this);
        var $field = $link.closest('.sk-settings-field');
        var $form  = $link.closest('form');
        var removeField      = $link.data('remove-field');
        var inputField       = $link.data('input-field');
        var defaultHolder    = $link.data('default-placeholder') || '';

        // 1. Set the remove flag
        $form.find('[name="' + removeField + '"]').val('1');
        // 2. Reset the input field (placeholder + skp-saved class)
        var $input = $form.find('[name="' + inputField + '"]');
        $input.val('').attr('placeholder', defaultHolder).removeClass('skp-saved');
        // 3. Hide the status pill(s) + remove link in the field
        $field.find('.sk-settings-status').remove();
        // 4. Submit the form — AJAX save deletes the user meta server-side.
        $form.trigger('submit');
    });

    /* ── Onchain + Lightning Connection Test Buttons ── */
    var skpAjax = config.ajaxUrl;
    var skpNonce = config.testNonce;

    // BTC Address: enable button when looks like a valid bitcoin address
    $('input[name="btc_address"]').on('input', function() {
        var v = $(this).val().trim();
        var ok = /^(bc1[a-z0-9]{25,90}|[13][a-km-zA-HJ-NP-Z1-9]{25,34})$/i.test(v);
        $('#skp-test-btcaddr').prop('disabled', !ok);
        $('#skp-test-btcaddr-result').text('');
    });

    // xpub: enable button when looks like xpub/ypub/zpub
    $('input[name="btc_xpub"]').on('input', function() {
        var v = $(this).val().trim();
        var ok = /^[xyz]pub[a-km-zA-HJ-NP-Z1-9]{100,120}$/i.test(v);
        $('#skp-test-xpub').prop('disabled', !ok);
        $('#skp-test-xpub-result').text('');
    });

    // NWC: enable button when input matches protocol
    $('input[name="nwc_connection"]').on('input', function() {
        var v = $(this).val().trim();
        $('#skp-test-nwc').prop('disabled', !/^nostr\+walletconnect:\/\/[0-9a-f]{64}\?/.test(v));
        $('#skp-test-nwc-result').text('');
    });

    // LNDHub: enable button when input matches protocol
    $('input[name="lndhub_connection"]').on('input', function() {
        var v = $(this).val().trim();
        $('#skp-test-lndhub').prop('disabled', !/^lndhub:\/\/.+@https?:\/\//.test(v));
        $('#skp-test-lndhub-result').text('');
    });

    // Lightning Address: enable button when looks like email or lnurl
    $('input[name="lightning_address"]').on('input', function() {
        var v = $(this).val().trim();
        var ok = /^[a-zA-Z0-9_.+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/.test(v) || /^lnurl1/i.test(v);
        $('#skp-test-lnaddr').prop('disabled', !ok);
        $('#skp-test-lnaddr-result').text('');
    });

    // Trigger on load (for pre-filled values)
    $('input[name="btc_address"]').trigger('input');
    $('input[name="lightning_address"]').trigger('input');

    function skpTest(btn, resultEl, action, dataFn, onError) {
        btn.on('click', function() {
            var $b = $(this), $r = $(resultEl);
            $b.prop('disabled', true);
            $r.html('<i class="fas fa-spinner fa-spin skp-test-spinner"></i> Teste...');
            $.post(skpAjax, $.extend({ action: action, nonce: skpNonce }, dataFn()), function(res) {
                $b.prop('disabled', false);
                if (res.success) {
                    $r.empty().append($('<span class="skp-test-ok"></span>').text(res.data.message || 'OK'));
                } else {
                    var msg = (res.data && res.data.message) ? res.data.message : 'Fehler';
                    // Text: the message can come from the wallet's own server.
                    $r.empty().append($('<span class="skp-test-err"></span>').text(msg));
                    if (typeof onError === 'function') onError(msg);
                }
            }).fail(function() {
                $b.prop('disabled', false);
                $r.html('<span class="skp-test-err">Netzwerkfehler</span>');
            });
        });
    }

    skpTest($('#skp-test-btcaddr'), '#skp-test-btcaddr-result', 'skp_test_btcaddr', function() {
        return { value: $('input[name="btc_address"]').val() };
    });
    skpTest($('#skp-test-xpub'), '#skp-test-xpub-result', 'skp_test_xpub', function() {
        return { value: $('input[name="btc_xpub"]').val() };
    });
    skpTest($('#skp-test-nwc'), '#skp-test-nwc-result', 'skp_test_nwc', function() {
        return { value: $('input[name="nwc_connection"]').val() };
    });
    skpTest($('#skp-test-lndhub'), '#skp-test-lndhub-result', 'skp_test_lndhub', function() {
        return { value: $('input[name="lndhub_connection"]').val() };
    });
    skpTest($('#skp-test-lnaddr'), '#skp-test-lnaddr-result', 'skp_test_lnaddr', function() {
        return { value: $('input[name="lightning_address"]').val() };
    }, function(message) {
        // A rejected Lightning address needs more than a red line of text:
        // the vendor needs to know which wallet works instead.
        skpShowLnaddrModal(message);
    });

    /**
     * Modal styled like the package info modal — reuses the same classes so
     * we don't end up with a second modal design.
     */
    function skpShowLnaddrModal(message) {
        var el = document.getElementById('skp-lnaddr-reject');
        if (!el) return;

        if (message) {
            var reason = el.querySelector('#skp-lnaddr-reject-reason');
            if (reason) reason.textContent = message;
        }

        el.classList.add('is-visible');
        var close = el.querySelector('.sk-pack-info__close');
        if (close) close.focus();
    }

    document.addEventListener('click', function (e) {
        if (!e.target || !e.target.closest) return;
        if (e.target.closest('#skp-lnaddr-reject .sk-pack-info__close')
            || e.target.closest('#skp-lnaddr-reject .sk-pack-info__backdrop')) {
            e.preventDefault();
            var el = document.getElementById('skp-lnaddr-reject');
            if (el) el.classList.remove('is-visible');
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var el = document.getElementById('skp-lnaddr-reject');
        if (el) el.classList.remove('is-visible');
    });

    // Was it rejected on save? Then explain it right away on load.
    if (window.skpLnaddrRejected) {
        skpShowLnaddrModal(window.skpLnaddrRejected);
    }
})(jQuery);
