/*
 * RD-API-Server admin interactions.
 * Plain jQuery + Bootstrap 5: API helpers, live forms, accessible feedback,
 * responsive navigation, dual-theme state, charts, and searchable comboboxes.
 */
(function ($, window, document) {
  'use strict';

  var RD = window.RD || {};
  var comboSequence = 0;
  var activeConfirm = null;
  var pendingConfirm = null;
  var confirmOwner = null;
  var sidebarFocusTimer = null;
  var supportsInert = 'inert' in document.createElement('div');

  /* API client */
  RD.api = function (opts) {
    opts = opts || {};
    var headers = $.extend({ Accept: 'application/json' }, opts.headers || {});
    var token = RD.token();
    var csrf = $('meta[name="csrf-token"]').attr('content');

    if (token) {
      headers.Authorization = 'Bearer ' + token;
    }
    if (csrf) {
      headers['X-CSRF-TOKEN'] = csrf;
    }

    return $.ajax({
      url: opts.url,
      method: opts.method || 'GET',
      data: opts.json ? JSON.stringify(opts.data) : opts.data,
      contentType: opts.json
        ? 'application/json'
        : (opts.contentType || 'application/x-www-form-urlencoded'),
      headers: headers,
      dataType: opts.dataType || 'json'
    });
  };

  RD.token = function (value) {
    if (typeof value !== 'undefined') {
      try {
        if (value === null) {
          window.localStorage.removeItem('rd_token');
        } else {
          window.localStorage.setItem('rd_token', value);
        }
      } catch (error) {
        // Storage can be unavailable in privacy-restricted browser contexts.
      }
      return value;
    }

    try {
      return window.localStorage.getItem('rd_token');
    } catch (error) {
      return null;
    }
  };

  /* Accessible toast notifications */
  RD.toast = function (message, type) {
    type = type || 'info';

    var $wrap = $('.rd-toasts');
    if (!$wrap.length) {
      $wrap = $('<div class="rd-toasts" aria-live="polite" aria-atomic="false"></div>')
        .appendTo('body');
    }

    var icons = {
      success: 'ri-checkbox-circle-line',
      error: 'ri-error-warning-line',
      warning: 'ri-alert-line',
      info: 'ri-information-line'
    };
    var role = type === 'error' ? 'alert' : 'status';
    var $toast = $('<div class="rd-toast"></div>')
      .addClass('rd-toast--' + type)
      .attr('role', role);
    var $icon = $('<i aria-hidden="true"></i>').addClass(icons[type] || icons.info);
    var $message = $('<span></span>').text(message);
    var $close = $(
      '<button type="button" class="rd-toast__close" aria-label="Dismiss notification">' +
        '<i class="ri-close-line" aria-hidden="true"></i>' +
      '</button>'
    );
    var timer;

    function remove() {
      window.clearTimeout(timer);
      $toast.addClass('is-leaving');
      window.setTimeout(function () {
        $toast.remove();
        if (!$wrap.children().length) {
          $wrap.remove();
        }
      }, 190);
    }

    $close.on('click', remove);
    $toast.on('mouseenter focusin', function () {
      window.clearTimeout(timer);
    });
    $toast.on('mouseleave focusout', function () {
      timer = window.setTimeout(remove, type === 'error' ? 6000 : 3600);
    });
    $toast.append($icon, $message, $close);
    $wrap.append($toast);
    timer = window.setTimeout(remove, type === 'error' ? 6000 : 3600);

    return $toast;
  };

  /* Live-save forms */
  function setLiveFormState($button, state) {
    var html = $button.data('rdOriginalHtml') || 'Save';

    if (state === 'saving') {
      html = '<span class="rd-spin" aria-hidden="true"></span> Saving...';
    } else if (state === 'saved') {
      html = '<i class="ri-check-line" aria-hidden="true"></i> Saved';
    }

    $button
      .attr('data-state', state)
      .attr('aria-busy', state === 'saving' ? 'true' : 'false')
      .html(html)
      .prop('disabled', state === 'saving');
  }

  function serializeLiveForm($form) {
    var data = {};

    $.each($form.serializeArray(), function (_, field) {
      var match = field.name.match(/^([^[]+)\[([^\]]*)\]$/);
      if (!match) {
        data[field.name] = field.value;
        return;
      }

      var base = match[1];
      var key = match[2];
      if (key === '') {
        (data[base] = data[base] || []).push(field.value);
      } else {
        (data[base] = data[base] || {})[key] = field.value;
      }
    });

    return data;
  }

  RD.bindLiveForms = function (root) {
    $(root || document).find('form.rd-liveform').each(function () {
      var $form = $(this);
      var $button = $form.find('.rd-btn--save').first();

      if (!$button.length || $form.data('rdLiveBound')) {
        return;
      }

      $form.data('rdLiveBound', true);
      $form.data('rdRevision', 0);
      $button.data('rdOriginalHtml', $button.html());
      setLiveFormState($button, 'idle');

      $form.on('input.rdLive change.rdLive', ':input', function () {
        $form.data('rdRevision', ($form.data('rdRevision') || 0) + 1);
        if ($button.attr('data-state') !== 'saving') {
          setLiveFormState($button, 'dirty');
        }
      });

      $form.on('submit.rdLive', function (event) {
        event.preventDefault();
        var submittedRevision = $form.data('rdRevision') || 0;
        setLiveFormState($button, 'saving');

        RD.api({
          url: $form.data('url'),
          method: ($form.data('method') || 'POST').toUpperCase(),
          json: true,
          data: serializeLiveForm($form)
        }).done(function (response) {
          if (response && typeof response.redirect === 'string' && response.redirect !== '') {
            window.location.assign(response.redirect);
            return;
          }

          if (response && response.error) {
            setLiveFormState($button, 'error');
            RD.toast(response.error, 'error');
            return;
          }

          if (($form.data('rdRevision') || 0) !== submittedRevision) {
            setLiveFormState($button, 'dirty');
            RD.toast('Earlier changes were saved; newer edits still need saving', 'warning');
            return;
          }

          setLiveFormState($button, 'saved');
          if (response && typeof response.warning === 'string' && response.warning !== '') {
            RD.toast(response.warning, 'warning');
          } else {
            RD.toast('Saved successfully', 'success');
          }
          window.setTimeout(function () {
            if (($form.data('rdRevision') || 0) === submittedRevision &&
                $button.attr('data-state') === 'saved') {
              setLiveFormState($button, 'idle');
            }
          }, 1600);
        }).fail(function (xhr) {
          if (RD.reauthRedirect && RD.reauthRedirect(xhr)) {
            return;
          }
          var response = xhr.responseJSON || {};
          setLiveFormState($button, 'error');
          RD.toast(response.error || response.message || 'Save failed', 'error');
        });
      });
    });
  };

  /* Modal transitions */
  function modalContext($modal) {
    var $element = $modal && $modal.jquery ? $modal : $($modal);
    var element = $element[0];
    if (!element || !window.bootstrap || !window.bootstrap.Modal) {
      return null;
    }
    return {
      $element: $element,
      modal: window.bootstrap.Modal.getOrCreateInstance(element)
    };
  }

  /*
   * Bootstrap 5.3 Modal.hide() returns early while a transition is running, including the
   * opening transition. Close now when the modal is settled, or queue one hide for `shown`
   * while it is opening. A per-element token and event namespace ensure a queued request
   * cannot close a later dialog that reuses the same element.
   */
  function closeModal($modal) {
    var context = modalContext($modal);
    if (!context) {
      return;
    }
    var $element = context.$element;
    var modal = context.modal;
    var closeToken = ($element.data('rdModalCloseToken') || 0) + 1;
    $element.data('rdModalCloseToken', closeToken);
    $element.data('rdModalShowToken', ($element.data('rdModalShowToken') || 0) + 1);
    $element.off('.rdModalShow').off('.rdModalClose');

    if (modal._isShown && modal._isTransitioning) {
      $element
        .one('shown.bs.modal.rdModalClose', function () {
          if ($element.data('rdModalCloseToken') !== closeToken) {
            return;
          }
          $element.off('.rdModalClose');
          modal.hide();
        })
        .one('hidden.bs.modal.rdModalClose', function () {
          if ($element.data('rdModalCloseToken') !== closeToken) {
            return;
          }
          $element.off('.rdModalClose');
        });
      return;
    }

    modal.hide();
  }

  /*
   * Bootstrap 5.3 Modal.show() returns early during a hide transition too. Show now when
   * settled, otherwise queue one show for `hidden`; the newest action cancels any queued close.
   */
  function showModal($modal) {
    var context = modalContext($modal);
    if (!context) {
      return;
    }
    var $element = context.$element;
    var modal = context.modal;
    var showToken = ($element.data('rdModalShowToken') || 0) + 1;
    $element.data('rdModalShowToken', showToken);
    $element.data('rdModalCloseToken', ($element.data('rdModalCloseToken') || 0) + 1);
    $element.off('.rdModalShow').off('.rdModalClose');

    if (modal._isTransitioning) {
      if (!modal._isShown) {
        $element.one('hidden.bs.modal.rdModalShow', function () {
          if ($element.data('rdModalShowToken') !== showToken) {
            return;
          }
          $element.off('.rdModalShow');
          modal.show();
        });
      }
      return;
    }

    if (!modal._isShown) {
      modal.show();
    }
  }

  RD.closeModal = closeModal;
  RD.showModal = showModal;

  /* Accessible confirmation dialog */
  function markConfirm(request, confirmed) {
    if (request.settled) {
      return false;
    }
    request.settled = true;
    request.confirmed = confirmed;
    if (activeConfirm === request) {
      activeConfirm = null;
    }
    return true;
  }

  function settleConfirm(request, confirmed) {
    if (!markConfirm(request, confirmed)) {
      return false;
    }
    request.deferred.resolve(confirmed);
    return true;
  }

  function restoreConfirmFocus(request) {
    var focusOrigin = request.focusOrigin;
    var focusable = focusOrigin && document.documentElement.contains(focusOrigin) &&
      typeof focusOrigin.focus === 'function';

    if (!request.parentModal || !document.documentElement.contains(request.$parentDialog[0])) {
      if (focusable) {
        window.setTimeout(function () {
          focusOrigin.focus();
        }, 0);
      }
      return;
    }

    request.$parentDialog
      .off('shown.bs.modal.rdConfirmRestore')
      .one('shown.bs.modal.rdConfirmRestore', function () {
        if (focusable) {
          focusOrigin.focus();
        }
      });
    showModal(request.$parentDialog);
  }

  function beginConfirm(request) {
    var $dialog = request.$dialog;
    confirmOwner = request;
    $dialog.off('hidden.bs.modal.rdConfirmParent');
    request.$parentDialog.off('hidden.bs.modal.rdConfirmParent');

    if (request.parentModal) {
      request.$parentDialog
        .one('hidden.bs.modal.rdConfirmParent', function () {
          showModal($dialog);
        });
      closeModal(request.$parentDialog);
      return;
    }

    showModal($dialog);
  }

  function ensureConfirmDialog() {
    var $dialog = $('#rdConfirmDialog');
    if ($dialog.length) {
      return $dialog;
    }

    $dialog = $(
      '<div class="modal fade" id="rdConfirmDialog" tabindex="-1" ' +
          'aria-labelledby="rdConfirmTitle" aria-describedby="rdConfirmMessage" aria-hidden="true">' +
        '<div class="modal-dialog modal-dialog-centered modal-sm">' +
          '<div class="modal-content">' +
            '<div class="modal-header">' +
              '<h2 class="modal-title fs-6" id="rdConfirmTitle">Confirm action</h2>' +
              '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>' +
            '</div>' +
            '<div class="modal-body">' +
              '<p class="m-0" id="rdConfirmMessage"></p>' +
              '<ul class="rd-confirm-effects" data-rd-confirm-effects hidden></ul>' +
              '<div class="rd-confirm-type" data-rd-confirm-type hidden>' +
                '<label class="rd-label" for="rdConfirmTypeInput">' +
                  'Type <code data-rd-confirm-word></code> to confirm' +
                '</label>' +
                '<input class="rd-input rd-input--mono" id="rdConfirmTypeInput" data-rd-confirm-input ' +
                  'type="text" autocomplete="off" autocapitalize="off" spellcheck="false" ' +
                  'aria-describedby="rdConfirmTypeHelp">' +
                '<span class="rd-help" id="rdConfirmTypeHelp">This action cannot be undone.</span>' +
              '</div>' +
            '</div>' +
            '<div class="modal-footer">' +
              '<button type="button" class="rd-btn rd-btn--ghost" data-bs-dismiss="modal">Cancel</button>' +
              '<button type="button" class="rd-btn rd-btn--danger" data-rd-confirm-accept disabled>Confirm</button>' +
            '</div>' +
          '</div>' +
        '</div>' +
      '</div>'
    ).appendTo('body');

    $dialog
      .on('rd:modal-dismiss.rdConfirmDialog', function () {
        var owner = confirmOwner;
        if (owner && activeConfirm === owner) {
          settleConfirm(owner, false);
        }
      })
      .on('hidden.bs.modal.rdConfirmDialog', function () {
        var owner = confirmOwner;
        confirmOwner = null;
        if (owner) {
          if (activeConfirm === owner) {
            settleConfirm(owner, false);
          }
          if (!owner.confirmed) {
            restoreConfirmFocus(owner);
          }
        }
        if (pendingConfirm) {
          var next = pendingConfirm;
          pendingConfirm = null;
          beginConfirm(next);
        }
      })
      .on('shown.bs.modal.rdConfirmDialog', function () {
        var owner = confirmOwner;
        if (!owner || activeConfirm !== owner) {
          return;
        }
        if (owner.required !== '') {
          owner.$typeInput.trigger('focus');
        } else {
          owner.$accept.trigger('focus');
        }
      })
      .on('click.rdConfirmDialog', '[data-rd-confirm-accept]', function () {
        var owner = confirmOwner;
        if (!owner || activeConfirm !== owner || !markConfirm(owner, true)) {
          return;
        }
        // Start the close before resolving: a .done callback may open a new
        // confirmation on this same element, and the old close must not hide it.
        closeModal($dialog);
        owner.deferred.resolve(true);
      });

    return $dialog;
  }

  RD.confirm = function (message, options) {
    options = options || {};
    var deferred = $.Deferred();
    var $dialog = ensureConfirmDialog();
    var $accept = $dialog.find('[data-rd-confirm-accept]');
    var focusOrigin = options.focusOrigin || document.activeElement;
    var $parentDialog = $(focusOrigin).closest('.modal.show').not($dialog).first();
    var request = { deferred: deferred, confirmed: false, settled: false };
    var modal;
    var parentModal = null;

    if (activeConfirm) {
      settleConfirm(activeConfirm, false);
    }
    activeConfirm = request;

    $dialog.find('#rdConfirmTitle').text(options.title || 'Confirm action');
    $dialog.find('#rdConfirmMessage').text(
      message || 'Are you sure? This action cannot be undone.'
    );

    // Side effects, one line each. They are what a dialog that only says "are you
    // sure" leaves out: what else the delete or the revoke takes with it.
    var effects = Array.isArray(options.effects) ? options.effects : [];
    var $effects = $dialog.find('[data-rd-confirm-effects]').empty();
    effects.forEach(function (effect) {
      $('<li>').text(String(effect)).appendTo($effects);
    });
    $effects.prop('hidden', effects.length === 0);

    // Type-to-confirm for the irreversible ones: the accept button stays disabled
    // until the operator has typed the object's name (or DELETE) exactly.
    var required = String(options.require || '').trim();
    var $typeBlock = $dialog.find('[data-rd-confirm-type]');
    var $typeInput = $dialog.find('[data-rd-confirm-input]');
    $typeBlock.prop('hidden', required === '');
    $dialog.find('[data-rd-confirm-word]').text(required);
    $typeInput.val('');
    $accept
      .text(options.action || 'Confirm')
      .removeClass('rd-btn--danger rd-btn--primary')
      .addClass(options.danger === false ? 'rd-btn--primary' : 'rd-btn--danger')
      .prop('disabled', required !== '');

    $typeInput
      .off('input.rdConfirmType')
      .on('input.rdConfirmType', function () {
        $accept.prop('disabled', String($typeInput.val() || '').trim() !== required);
      });

    request.required = required;
    request.focusOrigin = focusOrigin;
    request.$dialog = $dialog;
    request.$accept = $accept;
    request.$typeInput = $typeInput;
    request.$parentDialog = $parentDialog;

    if (window.bootstrap && window.bootstrap.Modal) {
      modal = window.bootstrap.Modal.getOrCreateInstance($dialog[0]);
      if ($parentDialog.length) {
        parentModal = window.bootstrap.Modal.getOrCreateInstance($parentDialog[0]);
      }
      request.parentModal = parentModal;

      if (modal._isTransitioning && !modal._isShown) {
        pendingConfirm = request;
      } else {
        beginConfirm(request);
      }
    } else {
      settleConfirm(request, false);
      RD.toast('Unable to open the confirmation dialog', 'error');
    }

    return deferred.promise();
  };

  RD.bindConfirms = function (root) {
    var $root = $(root || document);

    function optionsFor($trigger, focusOrigin) {
      return {
        title: $trigger.attr('data-confirm-title') || 'Confirm action',
        action: $trigger.attr('data-confirm-action') || 'Confirm',
        danger: $trigger.attr('data-confirm-tone') !== 'primary',
        effects: confirmEffects($trigger),
        require: $trigger.attr('data-confirm-require') || '',
        focusOrigin: focusOrigin || $trigger[0]
      };
    }

    // `data-confirm-effects` is a JSON array. Blade writes it with json_encode, so a
    // name containing a quote or a line break cannot break the dialog apart.
    function confirmEffects($trigger) {
      var raw = $trigger.attr('data-confirm-effects');
      if (!raw) {
        return [];
      }

      try {
        var parsed = JSON.parse(raw);
        if (Array.isArray(parsed)) {
          return parsed.map(function (effect) { return String(effect); });
        }
      } catch (error) {
        return [raw];
      }

      return [raw];
    }

    $root.off('click.rdConfirm', '[data-confirm]');
    $root.on('click.rdConfirm', '[data-confirm]', function (event) {
      var $trigger = $(this);

      if ($trigger.data('rdConfirmed')) {
        $trigger.removeData('rdConfirmed');
        return;
      }

      if ($trigger.is('button:not([type]), button[type="submit"], input[type="submit"]') &&
          $trigger.closest('form').length) {
        return;
      }

      if ($trigger.is(':disabled') || $trigger.attr('aria-disabled') === 'true') {
        return;
      }

      event.preventDefault();
      event.stopImmediatePropagation();

      var message = $trigger.attr('data-confirm') ||
        'Are you sure? This action cannot be undone.';

      RD.confirm(message, optionsFor($trigger)).done(function (confirmed) {
        if (confirmed) {
          $trigger.data('rdConfirmed', true);
          window.setTimeout(function () {
            $trigger[0].click();
          }, 0);
        }
      });
    });

    $root.off('submit.rdConfirm', 'form');
    $root.on('submit.rdConfirm', 'form', function (event) {
      var form = this;
      var $form = $(form);

      if ($form.data('rdConfirmed')) {
        $form.removeData('rdConfirmed');
        return;
      }

      var nativeEvent = event.originalEvent || event;
      var submitter = nativeEvent.submitter || null;
      var $trigger = submitter
        ? $(submitter)
        : $form.find('button[data-confirm]:not([type]), button[type="submit"][data-confirm], input[type="submit"][data-confirm]').first();
      if ((!$trigger.length || !$trigger.is('[data-confirm]')) && $form.is('[data-confirm]')) {
        $trigger = $form;
      }
      if (!$trigger.length || !$trigger.is('[data-confirm]')) {
        return;
      }

      event.preventDefault();
      event.stopImmediatePropagation();

      RD.confirm(
        $trigger.attr('data-confirm') || 'Are you sure? This action cannot be undone.',
        optionsFor($trigger, document.activeElement)
      ).done(function (confirmed) {
        if (!confirmed) {
          return;
        }

        $form.data('rdConfirmed', true);
        window.setTimeout(function () {
          if (typeof form.requestSubmit === 'function') {
            if (submitter) {
              form.requestSubmit(submitter);
            } else {
              form.requestSubmit();
            }
          } else {
            window.HTMLFormElement.prototype.submit.call(form);
          }
        }, 0);
      });
    });
  };

  /* Theme and application shell */
  function readStoredTheme() {
    try {
      var theme = window.localStorage.getItem('rd_theme');
      return theme === 'light' || theme === 'dark' ? theme : null;
    } catch (error) {
      return null;
    }
  }

  function updateThemeControls(theme) {
    $('[data-theme-toggle]').each(function () {
      var next = theme === 'dark' ? 'light' : 'dark';
      $(this)
        .attr('aria-label', 'Switch to ' + next + ' theme')
        .attr('title', 'Switch to ' + next + ' theme')
        .removeAttr('aria-pressed')
        .find('i')
        .attr('class', theme === 'dark' ? 'ri-sun-line' : 'ri-moon-line');
    });
  }

  RD.themeTokens = function () {
    var styles = window.getComputedStyle(document.documentElement);
    var value = function (name) {
      return styles.getPropertyValue(name).trim();
    };

    return {
      primary: value('--rd-primary'),
      success: value('--rd-success'),
      warning: value('--rd-warning'),
      danger: value('--rd-danger'),
      info: value('--rd-info'),
      border: value('--rd-border'),
      borderStrong: value('--rd-border-strong'),
      text: value('--rd-text'),
      textMuted: value('--rd-text-muted'),
      surface: value('--rd-surface'),
      surfaceRaised: value('--rd-surface-raised')
    };
  };

  RD.setTheme = function (theme, persist) {
    theme = theme === 'light' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', theme);
    document.documentElement.setAttribute('data-bs-theme', theme);
    updateThemeControls(theme);

    if (persist !== false) {
      try {
        window.localStorage.setItem('rd_theme', theme);
      } catch (error) {
        // The visual change still works when persistence is unavailable.
      }
    }

    document.dispatchEvent(new window.CustomEvent('rd:themechange', {
      detail: {
        theme: theme,
        tokens: RD.themeTokens()
      }
    }));

    return theme;
  };

  function setInert($element, inert) {
    if (!$element.length) {
      return;
    }

    if (supportsInert) {
      $element.prop('inert', inert);
      if (inert) {
        $element.attr('inert', '');
      } else {
        $element.removeAttr('inert');
      }
      return;
    }

    var focusable = 'a[href], button, input, select, textarea, [tabindex]';
    if (inert) {
      $element.attr('inert', '');
      $element.find(focusable).each(function () {
        var $item = $(this);
        if (!$item.is('[data-rd-inert-tabindex]')) {
          $item.attr('data-rd-inert-tabindex', $item.attr('tabindex') || '__none__');
          $item.attr('tabindex', '-1');
        }
      });
    } else {
      $element.removeAttr('inert');
      $element.find('[data-rd-inert-tabindex]').each(function () {
        var $item = $(this);
        var previous = $item.attr('data-rd-inert-tabindex');
        if (previous === '__none__') {
          $item.removeAttr('tabindex');
        } else {
          $item.attr('tabindex', previous);
        }
        $item.removeAttr('data-rd-inert-tabindex');
      });
    }
  }

  function syncSidebarAccessibility() {
    var mobile = window.innerWidth <= 991;
    var $sidebar = $('.rd-sidebar');
    var open = mobile && $sidebar.hasClass('is-open');
    var interactive = !mobile || open;

    $sidebar.attr('aria-hidden', interactive ? 'false' : 'true');
    setInert($sidebar, !interactive);
    setInert($('.rd-main'), open);
  }

  function setSidebar(open, returnFocus) {
    var $sidebar = $('.rd-sidebar');
    var $backdrop = $('.rd-sidebar__backdrop');
    var $toggle = $('.rd-sidebar__toggle');

    window.clearTimeout(sidebarFocusTimer);
    $sidebar.toggleClass('is-open', open);
    $backdrop.toggleClass('is-visible', open);
    $('body').toggleClass('rd-menu-open', open);
    $toggle.attr('aria-expanded', open ? 'true' : 'false');
    syncSidebarAccessibility();

    if (open) {
      sidebarFocusTimer = window.setTimeout(function () {
        $sidebar.find('a, button').filter(':visible').first().trigger('focus');
      }, 0);
    } else if (returnFocus) {
      $toggle.first().trigger('focus');
    }
  }

  function trapSidebarFocus(event) {
    var $sidebar = $('.rd-sidebar.is-open');
    if (window.innerWidth > 991 || !$sidebar.length || event.key !== 'Tab') {
      return false;
    }

    var $items = $sidebar
      .find('a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), [tabindex]:not([tabindex="-1"])')
      .filter(':visible');
    if (!$items.length) {
      return false;
    }

    var first = $items[0];
    var last = $items[$items.length - 1];
    if (event.shiftKey && (event.target === first || !$.contains($sidebar[0], event.target))) {
      event.preventDefault();
      last.focus();
      return true;
    }
    if (!event.shiftKey && (event.target === last || !$.contains($sidebar[0], event.target))) {
      event.preventDefault();
      first.focus();
      return true;
    }

    return false;
  }

  function readNavGroupState() {
    try {
      var state = JSON.parse(window.localStorage.getItem('rd_nav_groups') || '{}');
      return state && typeof state === 'object' ? state : {};
    } catch (error) {
      return {};
    }
  }

  function saveNavGroupState(id, expanded) {
    if (!id) {
      return;
    }
    try {
      var state = readNavGroupState();
      state[id] = expanded;
      window.localStorage.setItem('rd_nav_groups', JSON.stringify(state));
    } catch (error) {
      // Navigation remains usable when storage is unavailable.
    }
  }

  function restoreNavGroupState() {
    var state = readNavGroupState();
    $('.rd-nav__group-toggle').each(function () {
      var $toggle = $(this);
      var id = $toggle.attr('aria-controls');
      var hasActivePage = $toggle
        .closest('.rd-nav__group')
        .find('[aria-current="page"], .rd-nav__item.active').length > 0;
      // The group holding the current page stays open because it answers "where am I"; every
      // other group follows an explicit choice only, so a first visit shows eight readable
      // headers instead of every page at once. Without JavaScript nothing runs and all groups
      // stay expanded, which is how the server rendered them.
      var expanded = hasActivePage || state[id] === true;
      $toggle.attr('aria-expanded', expanded ? 'true' : 'false');
    });
  }

  function navFilterQuery(value) {
    return String(value || '').toLowerCase().replace(/\s+/g, ' ').trim();
  }

  function restoreNavFilter() {
    var $nav = $('.rd-nav');
    if (!$nav.length) {
      return;
    }

    $nav.removeClass('is-filtering');
    $nav.find('[data-nav-group]').each(function () {
      var $group = $(this);
      $group.removeAttr('hidden');
      $group.find('[data-nav-item]').removeClass('is-filtered-out');
    });
    $nav.find('[data-nav-empty]').prop('hidden', true);
    restoreNavGroupState();
  }

  function applyNavFilter(value) {
    var $nav = $('.rd-nav');
    if (!$nav.length) {
      return;
    }

    var query = navFilterQuery(value);
    if (query === '') {
      restoreNavFilter();
      return;
    }

    var matches = 0;
    $nav.addClass('is-filtering');

    $nav.find('[data-nav-group]').each(function () {
      var $group = $(this);
      var visible = 0;

      $group.find('[data-nav-item]').each(function () {
        var $item = $(this);
        var hit = String($item.text() || '').toLowerCase().indexOf(query) !== -1;
        $item.toggleClass('is-filtered-out', !hit);
        if (hit) {
          visible += 1;
        }
      });

      $group.prop('hidden', visible === 0);
      if (visible > 0) {
        $group.find('.rd-nav__group-toggle').attr('aria-expanded', 'true');
      }

      matches += visible;
    });

    $nav.find('[data-nav-empty]').prop('hidden', matches > 0);
  }

  function dismissTopModalOnEscape(event) {
    if (event.key !== 'Escape' || !window.bootstrap || !window.bootstrap.Modal) {
      return false;
    }

    var $originModal = $(event.target).closest('.modal');
    var $modal = $('.modal.show').last();

    // Bootstrap handles Escape on the modal itself once its opening transition
    // has finished. At that point the `show` class is already gone here.
    if (!$modal.length) {
      return $originModal.length > 0;
    }

    if ($modal.attr('data-bs-keyboard') === 'false') {
      return true;
    }

    // Escape can arrive while Bootstrap is still opening the modal; the shared
    // close helper queues the hide for `shown` and clears stale requests.
    $modal.triggerHandler('rd:modal-dismiss');
    closeModal($modal);

    return true;
  }

  function isModalBackdropPoint(element, event) {
    if (!event || event.target !== element) {
      return false;
    }
    var rect = element.getBoundingClientRect();
    var x = event.clientX - rect.left - element.clientLeft;
    var y = event.clientY - rect.top - element.clientTop;
    return x >= 0 && y >= 0 && x < element.clientWidth && y < element.clientHeight;
  }

  function modalBackdropAllowsDismiss(element) {
    var fallback = element.getAttribute('data-bs-backdrop');
    var backdrop = fallback;
    if (window.bootstrap && window.bootstrap.Modal) {
      var instance = window.bootstrap.Modal.getOrCreateInstance(element);
      if (instance && instance._config) {
        backdrop = instance._config.backdrop;
      }
    }
    if (backdrop === undefined || backdrop === null || backdrop === '') {
      backdrop = true;
    }
    return backdrop !== false && backdrop !== 'static' && backdrop !== 'false';
  }

  RD.bindShell = function () {
    var initial = readStoredTheme() || 'dark';
    RD.setTheme(initial, false);
    // A browser may restore a previous search into the box on reload; the list is rendered
    // unfiltered, so start from a known empty query.
    $('[data-nav-filter]').val('');
    restoreNavGroupState();

    var backdropPress = null;

    $(document)
      .off('mousedown.rdModalBackdrop')
      .on('mousedown.rdModalBackdrop', function (event) {
        backdropPress = event;
      })
      .off('click.rdModalDismiss', '[data-bs-dismiss="modal"]')
      .on('click.rdModalDismiss', '[data-bs-dismiss="modal"]', function () {
        var $modal = $(this).closest('.modal');
        if (!$modal.length) {
          return;
        }
        $modal.triggerHandler('rd:modal-dismiss');
        closeModal($modal);
      })
      .off('click.rdModalBackdrop', '.modal')
      .on('click.rdModalBackdrop', '.modal', function (event) {
        var pressed = backdropPress;
        backdropPress = null;
        if (!pressed || !isModalBackdropPoint(this, pressed) ||
            !isModalBackdropPoint(this, event) || !modalBackdropAllowsDismiss(this)) {
          return;
        }
        $(this).triggerHandler('rd:modal-dismiss');
        closeModal($(this));
      })
      .off('click.rdShell', '.rd-sidebar__toggle')
      .on('click.rdShell', '.rd-sidebar__toggle', function () {
        setSidebar(!$('.rd-sidebar').hasClass('is-open'), false);
      })
      .off('click.rdShellClose', '.rd-sidebar__close')
      .on('click.rdShellClose', '.rd-sidebar__close', function () {
        setSidebar(false, true);
      })
      .off('click.rdShellBackdrop', '.rd-sidebar__backdrop')
      .on('click.rdShellBackdrop', '.rd-sidebar__backdrop', function () {
        setSidebar(false, true);
      })
      .off('click.rdTheme', '[data-theme-toggle]')
      .on('click.rdTheme', '[data-theme-toggle]', function () {
        var current = document.documentElement.getAttribute('data-theme');
        RD.setTheme(current === 'light' ? 'dark' : 'light', true);
      })
      .off('click.rdNavGroup', '.rd-nav__group-toggle')
      .on('click.rdNavGroup', '.rd-nav__group-toggle', function () {
        var $toggle = $(this);
        var expanded = $toggle.attr('aria-expanded') !== 'false';
        var next = !expanded;
        $toggle.attr('aria-expanded', next ? 'true' : 'false');
        saveNavGroupState($toggle.attr('aria-controls'), next);
      })
      .off('input.rdNavFilter', '[data-nav-filter]')
      .on('input.rdNavFilter', '[data-nav-filter]', function () {
        applyNavFilter(this.value);
      })
      .off('keydown.rdNavFilter', '[data-nav-filter]')
      .on('keydown.rdNavFilter', '[data-nav-filter]', function (event) {
        if (event.key === 'Escape' && this.value !== '') {
          event.preventDefault();
          this.value = '';
          applyNavFilter('');
        }
      })
      .off('keydown.rdShell')
      .on('keydown.rdShell', function (event) {
        if (trapSidebarFocus(event)) {
          return;
        }
        if (dismissTopModalOnEscape(event)) {
          return;
        }

        if (event.key === 'Escape' && $('.rd-sidebar').hasClass('is-open')) {
          setSidebar(false, true);
        }
      });

    $(window)
      .off('resize.rdShell')
      .on('resize.rdShell', function () {
        if (window.innerWidth > 991 && $('.rd-sidebar').hasClass('is-open')) {
          setSidebar(false, false);
        }
        syncSidebarAccessibility();
      })
      .triggerHandler('resize.rdShell');

  };

  /* ApexCharts wrapper driven entirely by design tokens */
  function resolveChartColors(input, tokens) {
    var colors = input;
    if (!colors) {
      return [tokens.primary];
    }
    if (!Array.isArray(colors)) {
      colors = [colors];
    }

    return colors.map(function (color) {
      return tokens[color] || color;
    });
  }

  RD.areaChart = function (element, series, categories, colors) {
    if (!window.ApexCharts) {
      return null;
    }

    var target = typeof element === 'string'
      ? document.querySelector(element)
      : element;
    if (!target) {
      return null;
    }

    var tokens = RD.themeTokens();
    var mode = document.documentElement.getAttribute('data-theme') === 'light'
      ? 'light'
      : 'dark';
    var chart = new window.ApexCharts(target, {
      chart: {
        type: 'area',
        height: 280,
        toolbar: { show: false },
        fontFamily: 'inherit',
        foreColor: tokens.textMuted,
        background: 'transparent',
        animations: {
          enabled: !window.matchMedia('(prefers-reduced-motion: reduce)').matches
        }
      },
      theme: { mode: mode },
      series: series,
      colors: resolveChartColors(colors, tokens),
      dataLabels: { enabled: false },
      stroke: { curve: 'smooth', width: 2 },
      fill: { type: 'solid', opacity: 0.12 },
      grid: {
        borderColor: tokens.border,
        strokeDashArray: 3,
        padding: { left: 6, right: 8 }
      },
      xaxis: {
        categories: categories || [],
        axisBorder: { color: tokens.border },
        axisTicks: { color: tokens.border },
        labels: { style: { colors: tokens.textMuted } }
      },
      yaxis: {
        labels: { style: { colors: tokens.textMuted } }
      },
      legend: {
        labels: { colors: tokens.textMuted }
      },
      tooltip: { theme: mode }
    });

    chart.render();

    var updateTheme = function (event) {
      var next = event.detail || {};
      var nextTokens = next.tokens || RD.themeTokens();
      var nextMode = next.theme || 'dark';

      chart.updateOptions({
        chart: { foreColor: nextTokens.textMuted },
        theme: { mode: nextMode },
        colors: resolveChartColors(colors, nextTokens),
        grid: { borderColor: nextTokens.border },
        xaxis: {
          axisBorder: { color: nextTokens.border },
          axisTicks: { color: nextTokens.border },
          labels: { style: { colors: nextTokens.textMuted } }
        },
        yaxis: {
          labels: { style: { colors: nextTokens.textMuted } }
        },
        legend: {
          labels: { colors: nextTokens.textMuted }
        },
        tooltip: { theme: nextMode }
      }, false, true);
    };

    document.addEventListener('rd:themechange', updateTheme);
    chart.rdRemoveThemeListener = function () {
      document.removeEventListener('rd:themechange', updateTheme);
    };

    return chart;
  };

  /* WAI-ARIA searchable combobox */
  RD.bindCombobox = function (root) {
    $(root || document).find('.rd-combo').each(function () {
      var $combo = $(this);
      if ($combo.data('rdBound')) {
        return;
      }

      $combo.data('rdBound', true);
      comboSequence += 1;

      var $hidden = $combo.find('input[type="hidden"]').first();
      var $input = $combo.find('.rd-combo__input').first();
      var $menu = $combo.find('.rd-combo__menu').first();
      var url = $combo.data('url');

      // A combobox can start with a value already chosen — a filter restored from the URL, or
      // a form re-rendered after a validation error. `data-value` carries the id and the
      // server renders the matching label into the field.
      var presetValue = $combo.attr('data-value');
      if (presetValue && !$hidden.val()) {
        $hidden.val(presetValue);
        if (presetValue !== '' && !$input.val()) {
          $input.val($combo.attr('data-text') || '');
        }
      }

      // Multi-value mode. Selections become chips and the ids are written to a separate
      // hidden field as a comma-joined list, which is the shape the server already
      // accepts from the multi-selects this replaces — so nothing changes behind it.
      var multiple = $combo.hasClass('rd-combo--multi');
      var $chips = $combo.find('.rd-combo__chips').first();
      var $target = multiple ? $($combo.data('target')) : $();
      // Two ways to submit a multi-value selection, because the forms this replaces used
      // both: a single comma-joined field (data-target), or one input per value under an
      // array name (data-name). Emitting whichever the form already expects keeps every
      // controller and validation rule untouched.
      var fieldName = $combo.data('name');

      function chosenIds() {
        return $chips.find('.rd-combo__chip').map(function () {
          return String($(this).attr('data-id'));
        }).get();
      }

      function syncTarget() {
        var ids = chosenIds();

        if ($target.length) {
          $target.val(ids.join(',')).trigger('change');
        }

        if (fieldName) {
          $combo.find('input[type="hidden"][data-rd-value]').remove();
          $.each(ids, function (index, id) {
            $('<input type="hidden" data-rd-value>')
              .attr({ name: fieldName, value: id })
              .appendTo($combo);
          });
        }
      }

      function addChip(id, text) {
        id = String(id);
        if ($.inArray(id, chosenIds()) >= 0) {
          return;
        }
        var $chip = $('<span class="rd-combo__chip"></span>').attr('data-id', id);
        $('<span class="rd-combo__chip-text"></span>').text(text).appendTo($chip);
        $('<button type="button" class="rd-combo__chip-remove" tabindex="-1"></button>')
          // The label names what is being removed, so a screen reader hears
          // "Remove Support team" rather than a row of identical "Remove" buttons.
          .attr('aria-label', 'Remove ' + text)
          .html('&times;')
          .appendTo($chip);
        $chips.append($chip);
        syncTarget();
      }
      var listId = $menu.attr('id') || 'rd-combo-list-' + comboSequence;
      var timer = null;
      var activeIndex = -1;
      var requestNumber = 0;
      var request = null;
      var dismissed = false;

      $menu.attr({ id: listId, role: 'listbox' });
      $input.attr({
        role: 'combobox',
        'aria-autocomplete': 'list',
        'aria-controls': listId,
        'aria-expanded': 'false',
        autocomplete: 'off'
      });

      function items() {
        return $menu.find('.rd-combo__item');
      }

      function close(clear) {
        dismissed = true;
        window.clearTimeout(timer);
        requestNumber += 1;
        if (request && request.readyState !== 4) {
          request.abort();
        }
        request = null;
        $menu.removeClass('is-open');
        $input
          .attr('aria-expanded', 'false')
          .removeAttr('aria-activedescendant aria-busy');
        activeIndex = -1;
        if (clear) {
          $menu.empty();
        }
      }

      function open() {
        dismissed = false;
        $menu.addClass('is-open');
        $input.attr('aria-expanded', 'true');
      }

      function setActive(index) {
        var $items = items();
        if (!$items.length) {
          activeIndex = -1;
          return;
        }

        activeIndex = (index + $items.length) % $items.length;
        $items.removeClass('is-active').attr('aria-selected', 'false');
        var $active = $items.eq(activeIndex)
          .addClass('is-active')
          .attr('aria-selected', 'true');
        $input.attr('aria-activedescendant', $active.attr('id'));
        $active[0].scrollIntoView({ block: 'nearest' });
      }

      function choose($item) {
        if (!$item || !$item.length) {
          return;
        }

        if (multiple) {
          addChip($item.attr('data-id'), $item.text());
          // Cleared rather than filled: the box is now for the next selection, and
          // leaving the last choice in it makes the field read like a single value.
          $input.val('');
          close(false);
          $input.trigger('focus');
          return;
        }

        $hidden.val($item.attr('data-id'));
        $input.val($item.text());
        close(false);
        $hidden.trigger('change');
      }

      function render(results) {
        $menu.empty();
        activeIndex = -1;

        if (!results || !results.length) {
          $('<div class="rd-combo__empty" role="presentation">No matches</div>')
            .appendTo($menu);
        } else {
          $.each(results, function (index, result) {
            $('<div class="rd-combo__item"></div>')
              .attr({
                id: listId + '-option-' + index,
                role: 'option',
                'aria-selected': 'false',
                'data-id': result.id
              })
              .text(result.text)
              .appendTo($menu);
          });
        }

        open();
      }

      function search() {
        if (request && request.readyState !== 4) {
          request.abort();
        }
        var thisRequest = ++requestNumber;
        var query = String($input.val() || '').trim();
        if (!url) {
          return;
        }

        dismissed = false;
        $input.attr('aria-busy', 'true');
        request = RD.api({
          url: url + (url.indexOf('?') < 0 ? '?' : '&') +
            'q=' + window.encodeURIComponent(query)
        }).done(function (results) {
          if (thisRequest === requestNumber && !dismissed && document.activeElement === $input[0]) {
            render(results);
          }
        }).fail(function () {
          if (thisRequest === requestNumber && !dismissed) {
            close(true);
          }
        }).always(function () {
          if (thisRequest === requestNumber) {
            $input.removeAttr('aria-busy');
            request = null;
          }
        });
      }

      $input.on('input.rdCombo', function () {
        if (!multiple) {
          $hidden.val('');
        }
        dismissed = false;
        window.clearTimeout(timer);
        timer = window.setTimeout(search, 200);
      });

      $input.on('focus.rdCombo', function () {
        if ($menu.children().length) {
          open();
        } else {
          search();
        }
      });

      $input.on('keydown.rdCombo', function (event) {
        if (event.key === 'ArrowDown') {
          event.preventDefault();
          if (!$menu.hasClass('is-open')) {
            search();
          } else {
            setActive(activeIndex + 1);
          }
        } else if (event.key === 'ArrowUp') {
          event.preventDefault();
          if ($menu.hasClass('is-open')) {
            setActive(activeIndex < 0 ? items().length - 1 : activeIndex - 1);
          }
        } else if (event.key === 'Enter' && activeIndex >= 0) {
          event.preventDefault();
          choose(items().eq(activeIndex));
        } else if (event.key === 'Escape') {
          event.preventDefault();
          event.stopPropagation();
          close(false);
        } else if (event.key === 'Tab') {
          close(false);
        }
      });

      $menu.on('mouseenter.rdCombo', '.rd-combo__item', function () {
        setActive(items().index(this));
      });

      $menu.on('mousedown.rdCombo', '.rd-combo__item', function (event) {
        event.preventDefault();
        choose($(this));
      });

      $chips.on('click.rdCombo', '.rd-combo__chip-remove', function () {
        $(this).closest('.rd-combo__chip').remove();
        syncTarget();
        $input.trigger('focus');
      });

      if (multiple) {
        $input.on('keydown.rdComboChips', function (event) {
          // Backspace in an empty box removes the last chip, which is what every other
          // chip input does and what a user will try before reaching for the mouse.
          if (event.key === 'Backspace' && !$input.val()) {
            var $last = $chips.find('.rd-combo__chip').last();
            if ($last.length) {
              event.preventDefault();
              $last.remove();
              syncTarget();
            }
          }
        });
      }

      $(document).on('click.rdCombo' + comboSequence, function (event) {
        if (!$.contains($combo[0], event.target) && event.target !== $combo[0]) {
          close(false);
        }
      });
    });
  };

  /* Settings screen: tabs, the raw key/value grid and the unsaved-changes bar */
  function settingRow(key, value, canEdit) {
    var $row = $(
      '<div class="rd-card rd-card--quiet" data-setting-row>' +
        '<div class="rd-card__body rd-stack rd-stack--sm">' +
          '<div class="rd-form-grid rd-form-grid--2">' +
            '<input class="rd-input rd-input--mono" name="setting_keys[]" placeholder="key" aria-label="Setting key">' +
            '<input class="rd-input rd-input--mono" name="setting_values[]" placeholder="value" aria-label="Setting value">' +
          '</div>' +
          '<div class="rd-actions rd-actions--end">' +
            '<button type="button" class="rd-btn rd-btn--ghost rd-set-remove" aria-label="Remove setting">' +
              '<i class="ri-close-line" aria-hidden="true"></i> Remove' +
            '</button>' +
          '</div>' +
        '</div>' +
      '</div>'
    );
    $row.find('input[name="setting_keys[]"]').val(key || '');
    $row.find('input[name="setting_values[]"]').val(value === null || typeof value === 'undefined' ? '' : String(value));
    if (!canEdit) {
      $row.find('.rd-set-remove').remove();
    }
    return $row;
  }

  // A form's comparable state. "pairs" forms compare as a key -> value map, so reordering
  // nothing and re-adding a removed row are not counted as changes.
  function trackedState($form) {
    var state = {};
    if ($form.attr('data-rd-track') === 'pairs') {
      $form.find('[data-setting-row]').each(function () {
        var key = String($(this).find('input[name="setting_keys[]"]').val() || '').trim();
        if (key !== '') {
          state[key] = $(this).find('input[name="setting_values[]"]').val() || '';
        }
      });
      return state;
    }

    $form.find(':input[name]').not(':disabled').each(function () {
      var $input = $(this);
      state[$input.attr('name')] = $input.is(':checkbox') ? ($input.is(':checked') ? '1' : '') : String($input.val() || '');
    });
    return state;
  }

  function countChanges(initial, current) {
    var changes = 0;
    var seen = {};
    $.each(current, function (key, value) {
      seen[key] = true;
      if (!Object.prototype.hasOwnProperty.call(initial, key) || initial[key] !== value) {
        changes++;
      }
    });
    $.each(initial, function (key) {
      if (!seen[key]) {
        changes++;
      }
    });
    return changes;
  }

  RD.bindSettings = function (root) {
    $(root || document).find('[data-rd-settings]').each(function () {
      var $page = $(this);
      if ($page.data('rdSettingsBound')) {
        return;
      }
      $page.data('rdSettingsBound', true);

      var canEdit = $page.attr('data-can-edit') === '1';
      var $tabs = $page.find('[data-settings-tab]');
      var $forms = $page.find('form[data-rd-track]');
      var $bar = $page.find('[data-rd-savebar]');
      var $rows = $page.find('#settingRows');
      var $pairsForm = $rows.closest('form');
      var saving = false;

      function selectTab(name, focus) {
        var $tab = $tabs.filter('[data-settings-tab="' + name + '"]');
        if (!$tab.length) {
          return;
        }
        $tabs.attr('aria-selected', 'false').attr('tabindex', '-1');
        $tab.attr('aria-selected', 'true').attr('tabindex', '0');
        $page.find('[data-settings-pane]').prop('hidden', true);
        $page.find('[data-settings-pane="' + name + '"]').prop('hidden', false);
        if (focus) {
          $tab.trigger('focus');
        }
        if (window.history && typeof window.history.replaceState === 'function') {
          window.history.replaceState(null, '', '#' + name);
        }
      }

      $tabs.on('click', function () {
        selectTab($(this).attr('data-settings-tab'), false);
      });
      $tabs.on('keydown', function (event) {
        var index = $tabs.index(this);
        var next = null;
        if (event.key === 'ArrowRight') {
          next = (index + 1) % $tabs.length;
        } else if (event.key === 'ArrowLeft') {
          next = (index - 1 + $tabs.length) % $tabs.length;
        } else if (event.key === 'Home') {
          next = 0;
        } else if (event.key === 'End') {
          next = $tabs.length - 1;
        }
        if (next !== null) {
          event.preventDefault();
          selectTab($tabs.eq(next).attr('data-settings-tab'), true);
        }
      });
      var hash = (window.location.hash || '').replace(/^#/, '');
      if (hash && /^[a-z-]+$/.test(hash)) {
        selectTab(hash, false);
      }

      function renderPairs(map) {
        $rows.empty();
        var keys = Object.keys(map);
        if (!keys.length && canEdit) {
          $rows.append(settingRow('', '', canEdit));
        }
        keys.forEach(function (key) {
          $rows.append(settingRow(key, map[key], canEdit));
        });
      }

      if ($pairsForm.length) {
        var stored;
        try {
          stored = JSON.parse($pairsForm.attr('data-settings') || '{}') || {};
        } catch (error) {
          stored = {};
        }
        renderPairs(stored);
        $page.find('#addSetting').on('click', function () {
          $rows.append(settingRow('', '', canEdit));
          $rows.find('input[name="setting_keys[]"]').last().trigger('focus');
          refresh();
        });
        $rows.on('click', '.rd-set-remove', function () {
          $(this).closest('[data-setting-row]').remove();
          refresh();
        });
      }

      function snapshot() {
        $forms.each(function () {
          $(this).data('rdInitial', trackedState($(this)));
        });
      }

      function pending() {
        var total = 0;
        $forms.each(function () {
          var $form = $(this);
          var changes = countChanges($form.data('rdInitial') || {}, trackedState($form));
          $form.data('rdChanges', changes);
          total += changes;
        });
        return total;
      }

      function refresh() {
        if (!canEdit || !$bar.length) {
          return;
        }
        var total = pending();
        $bar.prop('hidden', total === 0);
        $bar.find('[data-rd-savebar-count]').text(
          total === 1 ? '1 unsaved change' : total + ' unsaved changes'
        );
      }

      function discard() {
        $forms.each(function () {
          var $form = $(this);
          var initial = $form.data('rdInitial') || {};
          if ($form.attr('data-rd-track') === 'pairs') {
            renderPairs(initial);
            return;
          }
          $form.find(':input[name]').not(':disabled').each(function () {
            var $input = $(this);
            var value = initial[$input.attr('name')] || '';
            if ($input.is(':checkbox')) {
              $input.prop('checked', value === '1');
            } else {
              $input.val(value);
            }
          });
        });
        refresh();
      }

      function save() {
        if (saving) {
          return;
        }
        var $dirty = $forms.filter(function () {
          return ($(this).data('rdChanges') || 0) > 0;
        });
        if (!$dirty.length) {
          return;
        }
        saving = true;
        var $save = $bar.find('[data-rd-savebar-save]');
        $save.prop('disabled', true).attr('aria-busy', 'true');

        var requests = $dirty.map(function () {
          var $form = $(this);
          return RD.api({
            url: $form.data('url'),
            method: ($form.data('method') || 'POST').toUpperCase(),
            json: true,
            data: serializeLiveForm($form)
          }).done(function () {
            var $password = $form.find('input[name="password"]');
            if ($password.length && $password.val()) {
              $password.attr('placeholder', $password.attr('data-saved-placeholder') || '');
            }
            $password.val('');
            $form.find('input[name="clear_password"]').prop('checked', false);
            $form.data('rdInitial', trackedState($form));
          });
        }).get();

        $.when.apply($, requests).done(function () {
          RD.toast('Settings saved', 'success');
        }).fail(function (xhr) {
          var response = (xhr && xhr.responseJSON) || {};
          RD.toast(response.error || response.message || 'Some settings could not be saved', 'error');
        }).always(function () {
          saving = false;
          $save.prop('disabled', false).attr('aria-busy', 'false');
          refresh();
        });
      }

      snapshot();
      refresh();
      $forms.on('input change', ':input', refresh);
      $forms.on('submit', function (event) {
        event.preventDefault();
        refresh();
        save();
      });
      $bar.find('[data-rd-savebar-save]').on('click', save);
      $bar.find('[data-rd-savebar-discard]').on('click', discard);
      $(window).on('beforeunload.rdSettings', function (event) {
        if (canEdit && pending() > 0) {
          event.preventDefault();
          event.returnValue = '';
          return '';
        }
        return undefined;
      });
    });
  };

  /* "/" focuses the page's search box */
  RD.bindQuickSearch = function () {
    // The search is focused on keyup, not keydown. Chromium still delivers a keypress to the
    // element that holds focus when the key is released, so focusing during keydown would put
    // the "/" itself into the box the shortcut just opened. Cancelling keydown alone is not
    // enough to stop that; arming here and acting on keyup is.
    var armed = false;

    $(document).off('keydown.rdQuickSearch keyup.rdQuickSearch');

    $(document).on('keydown.rdQuickSearch', function (event) {
      if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) {
        return;
      }

      // Never steal the key from someone typing in a field, or from a dialog that
      // owns the keyboard while it is open.
      var target = event.target;
      if (target && (target.isContentEditable ||
          /^(input|textarea|select)$/i.test(target.tagName || ''))) {
        return;
      }
      if ($('.modal.show').length) {
        return;
      }
      if (!$('[data-rd-quick-search]').filter(':visible').length) {
        return;
      }

      event.preventDefault();
      armed = true;
    });

    $(document).on('keyup.rdQuickSearch', function (event) {
      if (!armed) {
        return;
      }
      armed = false;

      if (event.key && event.key !== '/') {
        return;
      }

      var $search = $('[data-rd-quick-search]').filter(':visible').first();
      if (!$search.length) {
        return;
      }

      $search.trigger('focus');
      if (typeof $search[0].select === 'function') {
        $search[0].select();
      }
    });
  };

  /* Clipboard buttons */
  function fallbackCopy(source, text) {
    var temporary = null;
    var target = source;
    var focusOrigin = document.activeElement;
    var originalSelection = null;

    try {
      if (focusOrigin && typeof focusOrigin.selectionStart === 'number' &&
          typeof focusOrigin.selectionEnd === 'number') {
        originalSelection = {
          start: focusOrigin.selectionStart,
          end: focusOrigin.selectionEnd,
          direction: focusOrigin.selectionDirection
        };
      }
    } catch (error) {
      originalSelection = null;
    }

    if (!target || typeof target.select !== 'function') {
      temporary = document.createElement('textarea');
      temporary.value = text;
      temporary.setAttribute('readonly', '');
      temporary.style.position = 'fixed';
      temporary.style.opacity = '0';
      document.body.appendChild(temporary);
      target = temporary;
    }

    var copied;
    try {
      target.focus();
      target.select();
      copied = document.execCommand('copy');
    } catch (error) {
      copied = false;
    } finally {
      if (temporary) {
        temporary.remove();
      }
      if (focusOrigin && document.documentElement.contains(focusOrigin) &&
          typeof focusOrigin.focus === 'function') {
        try {
          focusOrigin.focus({ preventScroll: true });
        } catch (error) {
          focusOrigin.focus();
        }
        if (originalSelection && typeof focusOrigin.setSelectionRange === 'function') {
          try {
            focusOrigin.setSelectionRange(
              originalSelection.start,
              originalSelection.end,
              originalSelection.direction
            );
          } catch (error) {
            // Some input types do not support explicit selection ranges.
          }
        }
      }
    }
    return copied;
  }

  RD.bindCopyButtons = function (root) {
    $(root || document)
      .off('click.rdCopy', '[data-copy], [data-copy-text]')
      .on('click.rdCopy', '[data-copy], [data-copy-text]', function () {
        var selector = $(this).attr('data-copy');
        var source = null;
        try {
          source = selector ? document.querySelector(selector) : null;
        } catch (error) {
          source = null;
        }
        var text = source
          ? (source.value || source.textContent || '')
          : ($(this).attr('data-copy-text') || '');

        if (!text) {
          RD.toast('Unable to copy this value', 'error');
          return;
        }

        if (window.navigator.clipboard && window.isSecureContext) {
          window.navigator.clipboard.writeText(text).then(function () {
            RD.toast('Copied to clipboard', 'success');
          }).catch(function () {
            var copied = fallbackCopy(source, text);
            RD.toast(
              copied ? 'Copied to clipboard' : 'Unable to copy this value',
              copied ? 'success' : 'error'
            );
          });
          return;
        }

        var copied = fallbackCopy(source, text);
        RD.toast(copied ? 'Copied to clipboard' : 'Unable to copy this value', copied ? 'success' : 'error');
      });
  };

  /* Passkeys (WebAuthn) */
  function base64UrlToBuffer(value) {
    var normalised = String(value).replace(/-/g, '+').replace(/_/g, '/');
    while (normalised.length % 4 !== 0) {
      normalised += '=';
    }
    var binary = window.atob(normalised);
    var bytes = new Uint8Array(binary.length);
    for (var i = 0; i < binary.length; i += 1) {
      bytes[i] = binary.charCodeAt(i);
    }
    return bytes.buffer;
  }

  function bufferToBase64Url(buffer) {
    var bytes = new Uint8Array(buffer);
    var binary = '';
    for (var i = 0; i < bytes.length; i += 1) {
      binary += String.fromCharCode(bytes[i]);
    }
    return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  RD.webauthn = {
    supported: function () {
      return typeof window.PublicKeyCredential === 'function' &&
        !!(window.navigator && window.navigator.credentials);
    },

    /* Turn the server's JSON options into the Buffers the WebAuthn API requires. */
    creationOptions: function (options) {
      var publicKey = $.extend({}, options);
      publicKey.challenge = base64UrlToBuffer(options.challenge);
      if (options.user) {
        publicKey.user = $.extend({}, options.user, { id: base64UrlToBuffer(options.user.id) });
      }
      publicKey.excludeCredentials = (options.excludeCredentials || []).map(function (item) {
        return $.extend({}, item, { id: base64UrlToBuffer(item.id) });
      });
      return publicKey;
    },

    requestOptions: function (options) {
      var publicKey = $.extend({}, options);
      publicKey.challenge = base64UrlToBuffer(options.challenge);
      publicKey.allowCredentials = (options.allowCredentials || []).map(function (item) {
        return $.extend({}, item, { id: base64UrlToBuffer(item.id) });
      });
      return publicKey;
    },

    /* Serialise a PublicKeyCredential into the JSON the server validates. */
    serialize: function (credential) {
      var response = credential.response || {};
      var payload = {
        id: credential.id,
        rawId: bufferToBase64Url(credential.rawId),
        type: credential.type,
        response: {
          clientDataJSON: bufferToBase64Url(response.clientDataJSON)
        },
        clientExtensionResults: credential.getClientExtensionResults
          ? credential.getClientExtensionResults()
          : {}
      };

      if (typeof response.attestationObject !== 'undefined') {
        payload.response.attestationObject = bufferToBase64Url(response.attestationObject);
        if (typeof response.getTransports === 'function') {
          payload.response.transports = response.getTransports();
        }
      } else {
        payload.response.authenticatorData = bufferToBase64Url(response.authenticatorData);
        payload.response.signature = bufferToBase64Url(response.signature);
        payload.response.userHandle = response.userHandle
          ? bufferToBase64Url(response.userHandle)
          : null;
      }

      return payload;
    },

    message: function (error) {
      var name = error && error.name ? error.name : '';
      if (name === 'NotAllowedError') {
        return 'The passkey prompt was cancelled or timed out. Try again.';
      }
      if (name === 'InvalidStateError') {
        return 'That authenticator is already registered with this account.';
      }
      if (name === 'SecurityError') {
        return 'This browser refuses a passkey for this address. A passkey needs HTTPS, or localhost in development.';
      }
      if (name === 'NotSupportedError') {
        return 'This device has no authenticator that can create a passkey.';
      }
      return (error && error.message) || 'The passkey step failed.';
    },

    failure: function (xhr) {
      var response = (xhr && xhr.responseJSON) || {};
      return response.error || response.message || 'The passkey step failed.';
    }
  };

  /*
   * Run one WebAuthn ceremony against the server. `start` returns the options JSON, the
   * browser produces a credential, `finish` posts it back. Every page uses this pair so the
   * base64url handling and the error text live in one place.
   */
  RD.webauthnCeremony = function (spec) {
    var deferred = $.Deferred();

    if (!RD.webauthn.supported()) {
      deferred.reject('This browser cannot use passkeys.');
      return deferred.promise();
    }

    RD.api({ url: spec.optionsUrl, method: 'POST', json: true, data: spec.optionsData || {} })
      .done(function (response) {
        var options = (response && response.options) || {};
        var request;
        try {
          request = spec.create
            ? RD.webauthn.creationOptions(options)
            : RD.webauthn.requestOptions(options);
        } catch (error) {
          deferred.reject('The passkey challenge from the server was not readable.');
          return;
        }

        var call = spec.create
          ? window.navigator.credentials.create({ publicKey: request })
          : window.navigator.credentials.get({ publicKey: request });

        call.then(function (credential) {
          var body = $.extend({}, spec.verifyData || {}, {
            credential: RD.webauthn.serialize(credential)
          });

          RD.api({ url: spec.verifyUrl, method: 'POST', json: true, data: body })
            .done(function (result) { deferred.resolve(result || {}); })
            .fail(function (xhr) { deferred.reject(RD.webauthn.failure(xhr)); });
        }).catch(function (error) {
          deferred.reject(RD.webauthn.message(error));
        });
      })
      .fail(function (xhr) {
        deferred.reject(RD.webauthn.failure(xhr));
      });

    return deferred.promise();
  };

  /* A 423 from a sensitive route means "confirm your identity first": navigate, do not retry. */
  RD.reauthRedirect = function (xhr) {
    var response = (xhr && xhr.responseJSON) || {};
    if (xhr && xhr.status === 423 && typeof response.redirect === 'string' && response.redirect !== '') {
      window.location.assign(response.redirect);
      return true;
    }
    return false;
  };

  /*
   * Live status polling for a page region.
   *
   *   RD.livePoll({
   *     url: '/admin/devices/live?page=2',
   *     status: '#devicesLive',        // the .rd-live element (optional)
   *     interval: 15000,               // default 15s
   *     onData: function (data) {}     // called only on success
   *   });
   *
   * Three decisions worth keeping:
   *
   * - Chained timeouts, not setInterval. A slow response must not let two requests overtake
   *   each other, and a failed one must not keep firing at full speed.
   * - Nothing runs while the tab is hidden. An admin console left open overnight in a
   *   background tab should send zero requests, so visibility starts and stops the timer and
   *   aborts a request already in flight.
   * - Failure is visible, not silent. The status element moves to "Reconnecting" and the
   *   interval backs off (15s, 30s, 60s, up to 8x); a 401/419 stops polling entirely because
   *   the session is gone and the login page is the only useful next step.
   *
   * The DOM updates belong to the page (each renders its own cells), so this only owns the
   * timer, the request and the status element.
   */
  RD.livePoll = function (options) {
    options = options || {};

    var url = options.url;
    var interval = options.interval || 15000;
    var maxInterval = interval * 8;
    var onData = options.onData || function () {};
    var $status = options.status ? $(options.status) : $();
    var timer = null;
    var request = null;
    var failures = 0;
    var stopped = false;

    function setState(state, detail) {
      if (!$status.length) {
        return;
      }
      $status.attr('data-live-state', state);
      $status.find('.rd-live__text').text(detail || {
        live: 'Live',
        paused: 'Paused',
        stale: 'Reconnecting',
        off: 'Stopped'
      }[state] || 'Live');
    }

    function schedule(delay) {
      window.clearTimeout(timer);
      if (!stopped) {
        timer = window.setTimeout(poll, delay);
      }
    }

    function inFlight() {
      return request && request.readyState !== 4;
    }

    function poll() {
      if (stopped) {
        return;
      }

      if (document.visibilityState === 'hidden') {
        setState('paused');
        return;
      }

      request = RD.api({ url: url }).done(function (data) {
        failures = 0;
        setState('live');
        if ($status.length) {
          $status.attr('title', 'Last updated at ' + new Date().toLocaleTimeString());
        }
        onData(data || {});
        schedule(interval);
      }).fail(function (xhr) {
        // An abort is this code pausing on purpose, not a failure to report.
        if (xhr && xhr.statusText === 'abort') {
          return;
        }

        if (xhr && (xhr.status === 401 || xhr.status === 403 || xhr.status === 419)) {
          // Signed out or no longer allowed in: retrying cannot fix either, and hammering the
          // endpoint would just fill the log.
          setState('off', xhr.status === 403 ? 'No access' : 'Signed out');
          stopped = true;
          return;
        }

        failures += 1;
        setState('stale');
        schedule(Math.min(interval * Math.pow(2, failures), maxInterval));
      });
    }

    function onVisibility() {
      if (document.visibilityState === 'hidden') {
        window.clearTimeout(timer);
        if (inFlight()) {
          request.abort();
        }
        setState('paused');
        return;
      }

      // Back in view: refresh now rather than waiting out the interval, so the numbers are
      // never stale for the first fifteen seconds after someone looks at the page.
      poll();
    }

    document.addEventListener('visibilitychange', onVisibility);

    setState(document.visibilityState === 'hidden' ? 'paused' : 'live');
    // The page was just rendered with fresh data, so the first poll waits one interval.
    schedule(interval);

    return {
      refresh: poll,
      stop: function () {
        stopped = true;
        window.clearTimeout(timer);
        document.removeEventListener('visibilitychange', onVisibility);
        if (inFlight()) {
          request.abort();
        }
      }
    };
  };

  $(function () {
    RD.bindShell();
    RD.bindLiveForms(document);
    RD.bindConfirms(document);
    RD.bindCombobox(document);
    RD.bindCopyButtons(document);
    RD.bindSettings(document);
    RD.bindQuickSearch();

    // Page-level Blade scripts register their own ready handlers after this
    // bundle. Publish readiness on the next task so automation and extensions
    // only interact once every handler has had a chance to bind.
    window.setTimeout(function () {
      document.documentElement.setAttribute('data-rd-ready', 'true');
    }, 0);
  });

  window.RD = RD;
})(jQuery, window, document);
