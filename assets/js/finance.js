/* global TMRFin, TMRPanel, jQuery */
/**
 * Money book, order payments, staff pay, readymade stock/sales and PortPOS
 * settings. Sits on top of panel.js (TMRPanel.call / openModal / toast) and
 * only uses delegated events, so markup loaded later (order modal) just works.
 */
(function ($) {
    'use strict';

    if (typeof TMRFin === 'undefined' || typeof TMRPanel === 'undefined') {
        return;
    }

    var T = TMRFin.i18n || {};

    /* ------------------------------------------------------------------ */
    /* Helpers                                                              */
    /* ------------------------------------------------------------------ */

    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function num(v) {
        var n = parseFloat(v);
        return isNaN(n) ? 0 : n;
    }

    function money(n) {
        n = Math.round(num(n) * 100) / 100;
        return (TMRFin.currency || '৳') + ' ' + n.toLocaleString('en-US');
    }

    function pad2(n) { return n < 10 ? '0' + n : '' + n; }

    function dateDisplay(ymd) {
        var p = String(ymd || '').split('-');
        if (p.length !== 3) { return ''; }
        return parseInt(p[2], 10) + ' ' + TMRFin.months[parseInt(p[1], 10) - 1] + ', ' + p[0];
    }

    function reloadWith(message) {
        if (message) { TMRPanel.toastAfterReload(message); }
        window.location.reload();
    }

    function busy($btn, on) {
        $btn.prop('disabled', on).toggleClass('is-busy', on);
    }

    function methodChips(name, selected, prefix, methods) {
        var html = '<div class="tmr-fin-chips" role="radiogroup">';
        $.each(methods, function (key, label) {
            var id = prefix + '-' + key;
            html += '<label class="tmr-fin-chip tmr-fin-chip--' + esc(key) + '" for="' + esc(id) + '">'
                + '<input type="radio" id="' + esc(id) + '" name="' + esc(name) + '" value="' + esc(key) + '"' + (key === selected ? ' checked' : '') + ' />'
                + '<span>' + esc(label) + '</span></label>';
        });
        return html + '</div>';
    }

    function dateFieldHtml(name, value, id) {
        return '<div class="tmr-fin-date" data-tmr-date>'
            + '<input type="text" class="tmr-date-display-input tmr-fin-date__display" id="' + esc(id) + '" readonly autocomplete="off" value="' + esc(dateDisplay(value)) + '" />'
            + '<input type="hidden" class="tmr-fin-date__value" name="' + esc(name) + '" value="' + esc(value) + '" />'
            + '<div class="tmr-cal-popover tmr-fin-date__popover"></div>'
            + '</div>';
    }

    function setMethod($form, name, value) {
        $form.find('input[name="' + name + '"][value="' + value + '"]').prop('checked', true);
    }

    function setDate($field, ymd) {
        $field.find('.tmr-fin-date__value').val(ymd);
        $field.find('.tmr-fin-date__display').val(dateDisplay(ymd));
    }

    function resetDates($scope) {
        $scope.find('[data-tmr-date]').each(function () { setDate($(this), TMRFin.today); });
    }

    /* ------------------------------------------------------------------ */
    /* Date field: custom popover calendar (never the native date input)    */
    /* ------------------------------------------------------------------ */

    function renderCalendar($field) {
        var y = $field.data('calYear');
        var m = $field.data('calMonth');
        var selected = $field.find('.tmr-fin-date__value').val();
        var first = new Date(y, m, 1).getDay();
        var days = new Date(y, m + 1, 0).getDate();
        var html = '<div class="tmr-cal-nav">'
            + '<button type="button" class="tmr-cal-nav-btn" data-cal="prev">&lsaquo;</button>'
            + '<span class="tmr-cal-title">' + esc(TMRFin.months[m]) + ' ' + y + '</span>'
            + '<button type="button" class="tmr-cal-nav-btn" data-cal="next">&rsaquo;</button>'
            + '</div><div class="tmr-cal-grid">';
        $.each(TMRFin.days, function (i, d) { html += '<span class="tmr-cal-day-header">' + esc(d) + '</span>'; });
        for (var i = 0; i < first; i++) { html += '<span class="tmr-cal-day empty"></span>'; }
        for (var d = 1; d <= days; d++) {
            var ymd = y + '-' + pad2(m + 1) + '-' + pad2(d);
            var cls = 'tmr-cal-day';
            if (ymd === TMRFin.today) { cls += ' today'; }
            if (ymd === selected) { cls += ' selected'; }
            html += '<span class="' + cls + '" data-date="' + ymd + '">' + d + '</span>';
        }
        html += '</div><div class="tmr-fin-date__foot"><button type="button" class="tmr-fin-link-btn" data-cal="today">' + esc(T.today) + '</button></div>';
        $field.find('.tmr-fin-date__popover').html(html);
    }

    function closeCalendars($except) {
        $('.tmr-fin-date.is-open').not($except || []).removeClass('is-open').find('.tmr-fin-date__popover').hide();
    }

    $(document).on('click', '.tmr-fin-date__display', function (e) {
        e.stopPropagation();
        var $field = $(this).closest('.tmr-fin-date');
        if ($field.hasClass('is-open')) {
            closeCalendars();
            return;
        }
        closeCalendars($field);
        var value = $field.find('.tmr-fin-date__value').val() || TMRFin.today;
        var d = new Date(value + 'T00:00:00');
        $field.data('calYear', d.getFullYear()).data('calMonth', d.getMonth());
        renderCalendar($field);
        $field.addClass('is-open').find('.tmr-fin-date__popover').show();
    });

    $(document).on('click', '.tmr-fin-date__popover', function (e) {
        e.stopPropagation();
        var $field = $(this).closest('.tmr-fin-date');
        var $t = $(e.target).closest('[data-cal], .tmr-cal-day[data-date]');
        if (!$t.length) { return; }

        var action = $t.data('cal');
        if (action === 'prev' || action === 'next') {
            var m = $field.data('calMonth') + (action === 'next' ? 1 : -1);
            var y = $field.data('calYear');
            if (m < 0) { m = 11; y--; }
            if (m > 11) { m = 0; y++; }
            $field.data('calYear', y).data('calMonth', m);
            renderCalendar($field);
            return;
        }

        setDate($field, action === 'today' ? TMRFin.today : $t.data('date'));
        $field.find('.tmr-fin-date__value').trigger('change');
        closeCalendars();
    });

    $(document).on('click', function () { closeCalendars(); });

    // A custom range picked in the period bar shows the range as active.
    $(document).on('change', '.tmr-fin-period .tmr-fin-date__value', function () {
        $(this).closest('.tmr-fin-period').find('.tmr-fin-period__range').addClass('is-active');
    });

    /* ------------------------------------------------------------------ */
    /* Order payments: list, "টাকা জমা নিন", online payment link             */
    /* ------------------------------------------------------------------ */

    var payInfo = {};

    function payBlockHtml(info) {
        var html = '<div class="tmr-fin-pay">';
        html += '<div class="tmr-fin-pay__head"><span class="tmr-fin-pay__title">' + esc(T.payments) + '</span>';
        if (info.due > 0) {
            html += '<button type="button" class="tmr-btn-add tmr-btn-sm tmr-fin-pay-add" data-order="' + info.order_id + '">' + esc(T.addPayment) + '</button>';
        }
        html += '</div><ul class="tmr-fin-pay__list">';

        if (info.advance > 0) {
            html += '<li class="tmr-fin-pay__row is-advance"><span class="tmr-fin-pay__what">' + esc(T.advance)
                + (info.advance_method ? ' <span class="tmr-fin-method tmr-fin-method--' + esc(info.advance_method_key) + '">' + esc(info.advance_method) + '</span>' : '')
                + '</span><strong class="tmr-fin-pay__amount">' + money(info.advance) + '</strong><span class="tmr-fin-pay__act"></span></li>';
        }
        if (!info.payments.length) {
            html += '<li class="tmr-fin-pay__empty">' + esc(T.noPayments) + '</li>';
        }
        $.each(info.payments, function (i, p) {
            html += '<li class="tmr-fin-pay__row"><span class="tmr-fin-pay__what">' + esc(p.date)
                + ' <span class="tmr-fin-method tmr-fin-method--' + esc(p.method) + '">' + esc(p.method_label) + '</span>'
                + (p.note ? '<span class="tmr-fin-sub">' + esc(p.note) + '</span>' : '')
                + '</span><strong class="tmr-fin-pay__amount">' + money(p.amount) + '</strong>'
                + '<span class="tmr-fin-pay__act"><button type="button" class="tmr-icon-btn tmr-icon-btn-danger tmr-fin-pay-delete" data-id="' + p.id + '" data-order="' + info.order_id + '" title="' + esc(T.remove) + '">'
                + '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>'
                + '</button></span></li>';
        });
        html += '</ul>';

        html += '<div class="tmr-fin-pay__due' + (info.due > 0 ? '' : ' is-clear') + '">'
            + (info.due > 0 ? esc(T.dueNow) + ' <strong>' + money(info.due) + '</strong>' : '✓ ' + esc(T.fullyPaid))
            + '</div>';

        if (info.pay_link && info.due > 0) {
            var text = T.payMessage + ' ' + info.pay_link;
            var phone = String(info.phone || '').replace(/\D/g, '');
            if (phone.indexOf('0') === 0) { phone = '88' + phone; }
            var wa = 'https://wa.me/' + (phone ? phone : '') + '?text=' + encodeURIComponent(text);
            html += '<div class="tmr-fin-paylink"><span class="tmr-fin-paylink__label">' + esc(T.payLink) + '</span>'
                + '<div class="tmr-fin-paylink__row"><input type="text" readonly class="tmr-fin-paylink__url" value="' + esc(info.pay_link) + '" />'
                + '<button type="button" class="tmr-btn-outline tmr-btn-sm tmr-fin-paylink-copy">' + esc(T.copy) + '</button>'
                + '<a class="tmr-btn-outline tmr-btn-sm tmr-fin-paylink-wa" target="_blank" rel="noopener" href="' + esc(wa) + '">' + esc(T.sendWhatsApp) + '</a>'
                + '</div></div>';
        }

        return html + '</div>';
    }

    function renderPay(info) {
        if (!info || !info.order_id) { return; }
        payInfo[info.order_id] = info;
        var html = payBlockHtml(info);
        $('[data-tmr-order-pay="' + info.order_id + '"]').html(html);
        var $conf = $('#tmr-conf-payments');
        if ($conf.data('order') === info.order_id) {
            $conf.html(html);
            $('#tmr-conf-due').text(money(info.due));
        }
    }

    function afterPayChange(info, message) {
        // The order view page prints due/paid cells server-side, so it reloads;
        // the confirmation modal re-renders in place.
        if ($('[data-tmr-order-pay="' + info.order_id + '"][data-reload="1"]').length && !$('#tmr-conf-payments').is(':visible')) {
            reloadWith(message);
            return;
        }
        renderPay(info);
        TMRPanel.toast(message);
    }

    $(document).on('tmr:order-confirmation', function (e, data) {
        var $conf = $('#tmr-conf-payments');
        if (!data || !data.payment) { $conf.empty(); return; }
        $conf.data('order', data.payment.order_id);
        renderPay(data.payment);
    });

    $(function () {
        $('[data-tmr-order-pay]').each(function () {
            var id = parseInt($(this).attr('data-tmr-order-pay'), 10);
            if (!id) { return; }
            TMRPanel.call('tmr_order_payment_info', { order_id: id }, renderPay, function () {});
        });
    });

    function payModal() {
        var $m = $('#tmr-fin-pay-modal');
        if ($m.length) { return $m; }
        $m = $('<div class="tmr-modal tmr-fin-modal-top" id="tmr-fin-pay-modal">'
            + '<div class="tmr-modal-content"><div class="tmr-modal-head"><h2 class="tmr-fin-pay-modal-title"></h2>'
            + '<button type="button" class="tmr-modal-close">&times;</button></div>'
            + '<form id="tmr-fin-pay-form"><input type="hidden" name="order_id" value="0" />'
            + '<div class="tmr-modal-body">'
            + '<p class="tmr-fin-modal-lead tmr-fin-pay-modal-due"></p>'
            + '<div class="tmr-form-row tmr-form-row-duo"><div>'
            + '<label class="tmr-form-label" for="tmr-fin-pay-amount">' + esc(T.amount) + ' *</label>'
            + '<div class="tmr-money-field"><input type="number" step="0.01" min="0" name="amount" id="tmr-fin-pay-amount" required /></div>'
            + '</div><div><span class="tmr-form-label">' + esc(T.date) + '</span>' + dateFieldHtml('date', TMRFin.today, 'tmr-fin-pay-date') + '</div></div>'
            + '<div class="tmr-form-row"><span class="tmr-form-label">' + esc(T.receivedIn) + '</span>' + methodChips('method', 'cash', 'tmr-fin-pay-method', TMRFin.manualMethods) + '</div>'
            + '<div class="tmr-form-row"><label class="tmr-form-label" for="tmr-fin-pay-note">' + esc(T.note) + '</label><input type="text" name="note" id="tmr-fin-pay-note" /></div>'
            + '</div><div class="tmr-modal-foot"><button type="submit" class="tmr-btn-add">' + esc(T.save) + '</button></div>'
            + '</form></div></div>').appendTo('body');
        return $m;
    }

    $(document).on('click', '.tmr-fin-pay-add', function (e) {
        e.preventDefault();
        var id = parseInt($(this).data('order'), 10);
        var info = payInfo[id];
        if (!info) { return; }
        var $m = payModal();
        var $form = $m.find('form');
        $form[0].reset();
        $form.find('[name="order_id"]').val(id);
        $form.find('[name="amount"]').val(info.due).attr('max', info.due);
        setMethod($form, 'method', 'cash');
        resetDates($form);
        $m.find('.tmr-fin-pay-modal-title').text(String(T.orderPayTitle).replace('%s', info.order_no));
        $m.find('.tmr-fin-pay-modal-due').html(esc(T.dueNow) + ' <strong>' + money(info.due) + '</strong>');
        TMRPanel.openModal($m);
        setTimeout(function () { $form.find('[name="amount"]').trigger('focus').trigger('select'); }, 50);
    });

    $(document).on('submit', '#tmr-fin-pay-form', function (e) {
        e.preventDefault();
        var $form = $(this);
        var $btn = $form.find('[type="submit"]');
        busy($btn, true);
        TMRPanel.call('tmr_order_add_payment', $form.serialize(), function (info) {
            busy($btn, false);
            TMRPanel.closeModal($('#tmr-fin-pay-modal'));
            afterPayChange(info, T.paymentSaved);
        }, function (msg) {
            busy($btn, false);
            TMRPanel.toast(msg, true);
        });
    });

    $(document).on('click', '.tmr-fin-pay-delete', function (e) {
        e.preventDefault();
        if (!TMRPanel.confirmDelete(T.confirmDelete)) { return; }
        TMRPanel.call('tmr_order_delete_payment', { id: $(this).data('id') }, function (info) {
            if (info && info.order_id) { afterPayChange(info, T.deleted); }
        }, function (msg) { TMRPanel.toast(msg, true); });
    });

    $(document).on('click', '.tmr-fin-paylink-copy', function () {
        var $input = $(this).closest('.tmr-fin-paylink').find('.tmr-fin-paylink__url');
        var url = $input.val();
        var done = function () { TMRPanel.toast(T.copied); };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(url).then(done, function () { $input.trigger('select'); document.execCommand('copy'); done(); });
        } else {
            $input.trigger('select');
            document.execCommand('copy');
            done();
        }
    });

    /* ------------------------------------------------------------------ */
    /* Accounts: expense / income / transfer, ledger delete, opening balance */
    /* ------------------------------------------------------------------ */

    function syncNewCategory($form) {
        var isNew = $form.find('input[name="category"]:checked').val() === '__new';
        $form.find('.tmr-fin-new-cat').toggle(isNew);
        if (isNew) { $form.find('.tmr-fin-new-cat').trigger('focus'); }
    }

    $(document).on('click', '.tmr-fin-open-txn', function () {
        var kind = $(this).data('kind');
        var $m = $('#tmr-fin-txn-modal');
        var $form = $('#tmr-fin-txn-form');
        if (!$m.length) { return; }
        $form[0].reset();
        $form.find('[name="kind"]').val(kind);
        $form.find('.tmr-fin-only').each(function () {
            $(this).toggle($(this).data('for') === kind);
        });
        var $label = $form.find('.tmr-fin-method-label');
        $label.text($label.data(kind) || '');
        setMethod($form, 'method', 'cash');
        setMethod($form, 'to_method', 'bank');
        $form.find('input[name="category"]').first().prop('checked', true);
        $form.find('input[name="income_category"]').first().prop('checked', true);
        syncNewCategory($form);
        resetDates($form);
        $m.find('.tmr-fin-txn-title').text(kind === 'income' ? T.titleIncome : (kind === 'transfer' ? T.titleTransfer : T.titleExpense));
        TMRPanel.openModal($m);
        setTimeout(function () { $form.find('[name="amount"]').trigger('focus'); }, 50);
    });

    $(document).on('change', '#tmr-fin-txn-form input[name="category"]', function () {
        syncNewCategory($(this).closest('form'));
    });

    $(document).on('submit', '#tmr-fin-txn-form', function (e) {
        e.preventDefault();
        var $form = $(this);
        var $btn = $form.find('[type="submit"]');
        busy($btn, true);
        TMRPanel.call('tmr_save_txn', $form.serialize(), function () {
            reloadWith(T.saved);
        }, function (msg) {
            busy($btn, false);
            TMRPanel.toast(msg, true);
        });
    });

    $(document).on('click', '.tmr-fin-delete-txn', function () {
        if (!TMRPanel.confirmDelete(T.confirmDelete)) { return; }
        TMRPanel.call('tmr_delete_txn', { id: $(this).data('id') }, function () {
            reloadWith(T.deleted);
        }, function (msg) { TMRPanel.toast(msg, true); });
    });

    $(document).on('click', '#tmr-fin-open-settings', function () {
        TMRPanel.openModal($('#tmr-fin-settings-modal'));
    });

    $(document).on('submit', '#tmr-fin-settings-form', function (e) {
        e.preventDefault();
        var $btn = $(this).find('[type="submit"]');
        busy($btn, true);
        TMRPanel.call('tmr_save_ledger_settings', $(this).serialize(), function () {
            reloadWith(T.saved);
        }, function (msg) {
            busy($btn, false);
            TMRPanel.toast(msg, true);
        });
    });

    /* ------------------------------------------------------------------ */
    /* Staff pay                                                            */
    /* ------------------------------------------------------------------ */

    $(document).on('click', '.tmr-fin-staff-pay', function () {
        var $b = $(this);
        var $m = $('#tmr-fin-staff-pay-modal');
        var $form = $('#tmr-fin-staff-pay-form');
        $form[0].reset();
        $form.find('[name="staff_id"]').val($b.data('id'));
        $form.find('[name="month"]').val($b.data('month'));
        var remaining = num($b.data('remaining'));
        $form.find('[name="amount"]').val(remaining > 0 ? remaining : '');
        setMethod($form, 'method', 'cash');
        resetDates($form);
        $m.find('.tmr-fin-staff-pay-name').text($b.data('name'));
        TMRPanel.openModal($m);
        setTimeout(function () { $form.find('[name="amount"]').trigger('focus').trigger('select'); }, 50);
    });

    $(document).on('submit', '#tmr-fin-staff-pay-form', function (e) {
        e.preventDefault();
        var $btn = $(this).find('[type="submit"]');
        busy($btn, true);
        TMRPanel.call('tmr_staff_pay_save', $(this).serialize(), function () {
            reloadWith(T.staffPaySaved);
        }, function (msg) {
            busy($btn, false);
            TMRPanel.toast(msg, true);
        });
    });

    function staffDetailsHtml(d) {
        var s = d.summary;
        var html = '<div class="tmr-fin-kpis tmr-fin-kpis--compact">'
            + '<div class="tmr-fin-kpi"><span class="tmr-fin-kpi__label">' + esc(s.type === 'salary' ? T.salary : T.wage) + '</span><strong class="tmr-fin-kpi__value">' + money(s.earned) + '</strong></div>'
            + '<div class="tmr-fin-kpi"><span class="tmr-fin-kpi__label">' + esc(T.paid) + '</span><strong class="tmr-fin-kpi__value">' + money(s.paid) + '</strong></div>'
            + '<div class="tmr-fin-kpi tmr-fin-kpi--due"><span class="tmr-fin-kpi__label">' + esc(T.remaining) + '</span><strong class="tmr-fin-kpi__value">' + money(s.remaining) + '</strong></div>';
        if (s.balance !== null && s.balance !== undefined) {
            html += '<div class="tmr-fin-kpi"><span class="tmr-fin-kpi__label">' + esc(T.totalDue) + '</span><strong class="tmr-fin-kpi__value">' + money(s.balance) + '</strong></div>';
        }
        html += '</div>';

        if (s.type !== 'salary') {
            html += '<h3 class="tmr-fin-section-title">' + esc(T.workDone) + '</h3>';
            if (!d.lines.length) {
                html += '<p class="tmr-fin-muted">' + esc(T.noLines) + '</p>';
            } else {
                html += '<div class="tmr-table-cards"><table class="tmr-table tmr-fin-table"><thead><tr>'
                    + '<th>' + esc(T.date) + '</th><th>' + esc(T.order) + '</th><th>' + esc(T.dress) + '</th><th>' + esc(T.work) + '</th>'
                    + '<th class="tmr-fin-num">' + esc(T.qty) + '</th><th class="tmr-fin-num">' + esc(T.rate) + '</th><th class="tmr-fin-num">' + esc(T.amount) + '</th>'
                    + '</tr></thead><tbody>';
                $.each(d.lines, function (i, l) {
                    html += '<tr><td data-label="' + esc(T.date) + '">' + esc(l.date) + '</td><td data-label="' + esc(T.order) + '">#' + esc(l.order_no) + '</td>'
                        + '<td data-label="' + esc(T.dress) + '">' + esc(l.dress) + '</td><td data-label="' + esc(T.work) + '">' + esc(l.role) + '</td>'
                        + '<td data-label="' + esc(T.qty) + '" class="tmr-fin-num">' + esc(l.qty) + '</td><td data-label="' + esc(T.rate) + '" class="tmr-fin-num">' + money(l.rate) + '</td>'
                        + '<td data-label="' + esc(T.amount) + '" class="tmr-fin-num"><strong>' + money(l.amount) + '</strong></td></tr>';
                });
                html += '</tbody></table></div>';
            }
        }

        html += '<h3 class="tmr-fin-section-title">' + esc(T.paymentsMade) + '</h3>';
        if (!d.payments.length) {
            html += '<p class="tmr-fin-muted">' + esc(T.noStaffPay) + '</p>';
        } else {
            html += '<ul class="tmr-fin-pay__list">';
            $.each(d.payments, function (i, p) {
                html += '<li class="tmr-fin-pay__row"><span class="tmr-fin-pay__what">' + esc(p.date) + ' <span class="tmr-fin-method tmr-fin-method--' + esc(p.method) + '">' + esc(p.method_label) + '</span>'
                    + (p.note ? '<span class="tmr-fin-sub">' + esc(p.note) + '</span>' : '') + '</span>'
                    + '<strong class="tmr-fin-pay__amount">' + money(p.amount) + '</strong>'
                    + '<span class="tmr-fin-pay__act"><button type="button" class="tmr-icon-btn tmr-icon-btn-danger tmr-fin-staff-pay-delete" data-id="' + p.id + '" title="' + esc(T.remove) + '">'
                    + '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>'
                    + '</button></span></li>';
            });
            html += '</ul>';
        }
        return html;
    }

    $(document).on('click', '.tmr-fin-staff-details', function () {
        var $b = $(this);
        var $m = $('#tmr-fin-staff-details-modal');
        var $body = $('#tmr-fin-staff-details-body');
        var month = String($b.data('month'));
        var p = month.split('-');
        $m.find('.tmr-fin-staff-details-title').text($b.data('name') + ' — ' + TMRFin.months[parseInt(p[1], 10) - 1] + ' ' + p[0]);
        $body.html(TMRPanel.skeletonLines ? TMRPanel.skeletonLines(5) : esc(T.loading));
        TMRPanel.openModal($m);
        TMRPanel.call('tmr_staff_pay_details', { staff_id: $b.data('id'), month: month }, function (d) {
            $body.html(staffDetailsHtml(d));
        }, function (msg) { $body.html('<p class="tmr-fin-muted">' + esc(msg) + '</p>'); });
    });

    $(document).on('click', '.tmr-fin-staff-pay-delete', function () {
        if (!TMRPanel.confirmDelete(T.confirmDelete)) { return; }
        TMRPanel.call('tmr_staff_pay_delete', { id: $(this).data('id') }, function () {
            reloadWith(T.deleted);
        }, function (msg) { TMRPanel.toast(msg, true); });
    });

    /* ------------------------------------------------------------------ */
    /* Readymade: products                                                  */
    /* ------------------------------------------------------------------ */

    function sizeRow(size, qty, lockSize) {
        return '<div class="tmr-fin-size-row">'
            + '<input type="text" name="sizes[]" class="tmr-fin-size-row__size" value="' + esc(size) + '" placeholder="' + esc(T.sizePlaceholder) + '"' + (lockSize ? ' readonly' : '') + ' />'
            + '<input type="number" name="qty[]" class="tmr-fin-size-row__qty" min="0" step="1" value="' + esc(qty) + '" placeholder="0" />'
            + (lockSize ? '<span class="tmr-fin-size-row__gap"></span>' : '<button type="button" class="tmr-icon-btn tmr-fin-size-row__remove" title="' + esc(T.remove) + '">&times;</button>')
            + '</div>';
    }

    function stockEntries(stock) {
        var out = [];
        if ($.isArray(stock)) { return out; }
        $.each(stock || {}, function (size, qty) { out.push([size, parseInt(qty, 10) || 0]); });
        return out;
    }

    $(document).on('click', '#tmr-rm-add-product', function () {
        var $m = $('#tmr-rm-product-modal');
        var $form = $('#tmr-rm-product-form');
        $form[0].reset();
        $form.find('[name="id"]').val(0);
        $form.find('[name="low_stock"]').val(2);
        $form.find('[name="status"]').prop('checked', true);
        TMRPanel.syncStatusToggle($form.find('[name="status"]'));
        $('#tmr-rm-size-rows').html(sizeRow('', ''));
        $m.find('.tmr-rm-product-title').text(T.newProduct);
        TMRPanel.openModal($m);
        setTimeout(function () { $form.find('[name="name"]').trigger('focus'); }, 50);
    });

    $(document).on('click', '.tmr-rm-edit-product', function () {
        var $m = $('#tmr-rm-product-modal');
        var $form = $('#tmr-rm-product-form');
        TMRPanel.call('tmr_rm_get_product', { id: $(this).data('id') }, function (p) {
            $form[0].reset();
            $form.find('[name="id"]').val(p.id);
            $form.find('[name="name"]').val(p.name);
            $form.find('[name="type"]').val(p.type);
            $form.find('[name="buy_price"]').val(p.buy_price || '');
            $form.find('[name="sell_price"]').val(p.sell_price || '');
            $form.find('[name="low_stock"]').val(p.low_stock);
            $form.find('[name="status"]').prop('checked', p.status === 'publish');
            TMRPanel.syncStatusToggle($form.find('[name="status"]'));
            var rows = '';
            $.each(stockEntries(p.stock), function (i, e) { rows += sizeRow(e[0], e[1]); });
            $('#tmr-rm-size-rows').html(rows || sizeRow('', ''));
            $m.find('.tmr-rm-product-title').text(T.editProduct);
            TMRPanel.openModal($m);
        }, function (msg) { TMRPanel.toast(msg, true); });
    });

    $(document).on('click', '#tmr-rm-add-size', function () {
        $('#tmr-rm-size-rows').append(sizeRow('', ''));
        $('#tmr-rm-size-rows .tmr-fin-size-row__size').last().trigger('focus');
    });

    $(document).on('click', '#tmr-rm-stock-add-size', function () {
        $('#tmr-rm-stock-rows').append(sizeRow('', ''));
        $('#tmr-rm-stock-rows .tmr-fin-size-row__size').last().trigger('focus');
    });

    $(document).on('click', '.tmr-fin-size-row__remove', function () {
        var $rows = $(this).closest('.tmr-fin-size-rows');
        $(this).closest('.tmr-fin-size-row').remove();
        if (!$rows.children().length && $rows.is('#tmr-rm-size-rows')) { $rows.html(sizeRow('', '')); }
        $rows.trigger('input');
    });

    // Size presets fill in any sizes not already listed; empty rows make way.
    $(document).on('click', '.tmr-fin-size-presets [data-sizes]', function () {
        var $rows = $('#tmr-rm-size-rows');
        var have = {};
        $rows.find('.tmr-fin-size-row').each(function () {
            var size = $.trim($(this).find('.tmr-fin-size-row__size').val());
            if (size) { have[size] = true; } else if (!$.trim($(this).find('.tmr-fin-size-row__qty').val())) { $(this).remove(); }
        });
        $.each(String($(this).data('sizes')).split(','), function (i, size) {
            if (!have[size]) { $rows.append(sizeRow(size, '')); }
        });
    });

    $(document).on('click', '.tmr-fin-suggest__item', function () {
        $('#tmr-rm-type').val($(this).data('value')).trigger('focus');
    });

    $(document).on('submit', '#tmr-rm-product-form', function (e) {
        e.preventDefault();
        var $btn = $(this).find('[type="submit"]');
        busy($btn, true);
        TMRPanel.call('tmr_rm_save_product', $(this).serialize(), function () {
            reloadWith(T.saved);
        }, function (msg) {
            busy($btn, false);
            TMRPanel.toast(msg, true);
        });
    });

    $(document).on('click', '.tmr-rm-delete-product', function () {
        if (!TMRPanel.confirmDelete(T.confirmProduct)) { return; }
        TMRPanel.call('tmr_rm_delete_product', { id: $(this).data('id') }, function () {
            reloadWith(T.deleted);
        }, function (msg) { TMRPanel.toast(msg, true); });
    });

    /* Stock in (buying) ------------------------------------------------- */

    function stockTotal() {
        var qty = 0;
        $('#tmr-rm-stock-rows .tmr-fin-size-row__qty').each(function () { qty += Math.max(0, parseInt($(this).val(), 10) || 0); });
        $('#tmr-rm-stock-total').text(money(qty * num($('#tmr-rm-stock-cost').val())));
    }

    $(document).on('click', '.tmr-rm-stock-in', function () {
        var $m = $('#tmr-rm-stock-modal');
        var $form = $('#tmr-rm-stock-form');
        TMRPanel.call('tmr_rm_get_product', { id: $(this).data('id') }, function (p) {
            $form[0].reset();
            $form.find('[name="product_id"]').val(p.id);
            $m.find('.tmr-rm-stock-name').text(p.name);
            var rows = '';
            $.each(stockEntries(p.stock), function (i, e) { rows += sizeRow(e[0], '', true); });
            $('#tmr-rm-stock-rows').html(rows || sizeRow('', ''));
            $form.find('[name="unit_cost"]').val(p.buy_price || '');
            setMethod($form, 'method', 'cash');
            resetDates($form);
            stockTotal();
            TMRPanel.openModal($m);
            setTimeout(function () { $('#tmr-rm-stock-rows .tmr-fin-size-row__qty').first().trigger('focus'); }, 50);
        }, function (msg) { TMRPanel.toast(msg, true); });
    });

    $(document).on('input change', '#tmr-rm-stock-form', stockTotal);

    $(document).on('submit', '#tmr-rm-stock-form', function (e) {
        e.preventDefault();
        var $btn = $(this).find('[type="submit"]');
        busy($btn, true);
        TMRPanel.call('tmr_rm_stock_in', $(this).serialize(), function () {
            reloadWith(T.saved);
        }, function (msg) {
            busy($btn, false);
            TMRPanel.toast(msg, true);
        });
    });

    /* Sale ---------------------------------------------------------------- */

    var catalog = {};
    $.each(TMRFin.catalog || [], function (i, p) { catalog[p.id] = p; });

    function productOptionsHtml(filter) {
        var html = '';
        var q = $.trim(filter || '').toLowerCase();
        $.each(TMRFin.catalog || [], function (i, p) {
            if (q && (p.name + ' ' + p.type).toLowerCase().indexOf(q) === -1) { return; }
            var total = 0;
            $.each(stockEntries(p.stock), function (j, e) { total += e[1]; });
            html += '<button type="button" class="tmr-fin-pick__item' + (total ? '' : ' is-empty') + '" data-id="' + p.id + '">'
                + '<span class="tmr-fin-pick__name">' + esc(p.name) + (p.type ? ' <small>' + esc(p.type) + '</small>' : '') + '</span>'
                + '<span class="tmr-fin-pick__meta">' + money(p.price) + ' · ' + (total ? esc(T.inStock) + ' ' + total : esc(T.outOfStock)) + '</span>'
                + '</button>';
        });
        return html || '<div class="tmr-fin-pick__none">' + esc(T.noProducts) + '</div>';
    }

    function saleLineHtml() {
        return '<div class="tmr-fin-sale-line" data-product="0" data-size="">'
            + '<div class="tmr-fin-pick">'
            + '<button type="button" class="tmr-fin-pick__btn"><span class="tmr-fin-pick__label">' + esc(T.pickProduct) + '</span>'
            + '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"></polyline></svg></button>'
            + '<div class="tmr-fin-pick__menu"><input type="text" class="tmr-fin-pick__search" placeholder="' + esc(T.search) + '" autocomplete="off" />'
            + '<div class="tmr-fin-pick__list"></div></div>'
            + '</div>'
            + '<div class="tmr-fin-sale-line__sizes"></div>'
            + '<div class="tmr-fin-sale-line__nums">'
            + '<label><span>' + esc(T.qty) + '</span><input type="number" class="tmr-fin-sale-line__qty" min="1" step="1" value="1" /></label>'
            + '<label><span>' + esc(T.price) + '</span><input type="number" class="tmr-fin-sale-line__price" min="0" step="0.01" /></label>'
            + '<strong class="tmr-fin-sale-line__amount">' + money(0) + '</strong>'
            + '<button type="button" class="tmr-icon-btn tmr-fin-sale-line__remove" title="' + esc(T.remove) + '">&times;</button>'
            + '</div></div>';
    }

    function renderLineSizes($line) {
        var p = catalog[$line.data('product')];
        var $box = $line.find('.tmr-fin-sale-line__sizes').empty();
        if (!p) { return; }
        var entries = stockEntries(p.stock);
        var html = '';
        $.each(entries, function (i, e) {
            html += '<button type="button" class="tmr-fin-size-pick' + (e[1] > 0 ? '' : ' is-out') + '" data-size="' + esc(e[0]) + '" data-stock="' + e[1] + '"' + (e[1] > 0 ? '' : ' disabled') + '>'
                + esc(e[0]) + ' <small>' + e[1] + '</small></button>';
        });
        $box.html('<span class="tmr-fin-sale-line__hint">' + esc(T.size) + '</span>' + (html || '<span class="tmr-fin-muted">' + esc(T.outOfStock) + '</span>'));
        var inStock = $.grep(entries, function (e) { return e[1] > 0; });
        if (inStock.length === 1) { $box.find('[data-size="' + inStock[0][0] + '"]').trigger('click'); }
    }

    function saleTotal() {
        var sum = 0;
        $('#tmr-rm-sale-lines .tmr-fin-sale-line').each(function () {
            var $l = $(this);
            var amount = Math.max(0, parseInt($l.find('.tmr-fin-sale-line__qty').val(), 10) || 0) * num($l.find('.tmr-fin-sale-line__price').val());
            $l.find('.tmr-fin-sale-line__amount').text(money(amount));
            sum += amount;
        });
        $('#tmr-rm-sale-total').text(money(Math.max(0, sum - num($('#tmr-rm-sale-discount').val()))));
    }

    function resetSaleModal() {
        var $form = $('#tmr-rm-sale-form');
        $form.show()[0].reset();
        $('#tmr-rm-sale-modal .tmr-fin-sale-done').remove();
        $('#tmr-rm-sale-lines').html(saleLineHtml());
        setMethod($form, 'method', 'cash');
        resetDates($form);
        saleTotal();
    }

    $(document).on('click', '#tmr-rm-new-sale', function () {
        resetSaleModal();
        TMRPanel.openModal($('#tmr-rm-sale-modal'));
    });

    $(document).on('click', '#tmr-rm-sale-add-line', function () {
        $('#tmr-rm-sale-lines').append(saleLineHtml());
    });

    $(document).on('click', '.tmr-fin-sale-line__remove', function () {
        var $lines = $('#tmr-rm-sale-lines');
        $(this).closest('.tmr-fin-sale-line').remove();
        if (!$lines.children().length) { $lines.html(saleLineHtml()); }
        saleTotal();
    });

    $(document).on('click', '.tmr-fin-pick__btn', function (e) {
        e.stopPropagation();
        var $pick = $(this).closest('.tmr-fin-pick');
        var open = $pick.hasClass('is-open');
        $('.tmr-fin-pick.is-open').removeClass('is-open');
        if (open) { return; }
        $pick.find('.tmr-fin-pick__search').val('');
        $pick.find('.tmr-fin-pick__list').html(productOptionsHtml(''));
        $pick.addClass('is-open');
        setTimeout(function () { $pick.find('.tmr-fin-pick__search').trigger('focus'); }, 20);
    });

    $(document).on('click', '.tmr-fin-pick__menu', function (e) { e.stopPropagation(); });
    $(document).on('click', function () { $('.tmr-fin-pick.is-open').removeClass('is-open'); });

    $(document).on('input', '.tmr-fin-pick__search', function () {
        $(this).siblings('.tmr-fin-pick__list').html(productOptionsHtml($(this).val()));
    });

    $(document).on('keydown', '.tmr-fin-pick__search', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $(this).siblings('.tmr-fin-pick__list').find('.tmr-fin-pick__item').first().trigger('click');
        }
    });

    $(document).on('click', '.tmr-fin-pick__item', function () {
        var p = catalog[$(this).data('id')];
        var $line = $(this).closest('.tmr-fin-sale-line');
        if (!p) { return; }
        $line.data('product', p.id).data('size', '').attr('data-product', p.id);
        $line.find('.tmr-fin-pick__label').text(p.name);
        $line.find('.tmr-fin-pick').removeClass('is-open').addClass('has-value');
        $line.find('.tmr-fin-sale-line__price').val(p.price || '');
        renderLineSizes($line);
        saleTotal();
    });

    $(document).on('click', '.tmr-fin-size-pick', function () {
        var $b = $(this);
        var $line = $b.closest('.tmr-fin-sale-line');
        $b.addClass('is-active').siblings('.tmr-fin-size-pick').removeClass('is-active');
        $line.data('size', String($b.data('size')));
        var $qty = $line.find('.tmr-fin-sale-line__qty').attr('max', $b.data('stock'));
        if ((parseInt($qty.val(), 10) || 0) > $b.data('stock')) { $qty.val($b.data('stock')); }
        saleTotal();
    });

    $(document).on('input change', '#tmr-rm-sale-form', saleTotal);

    $(document).on('submit', '#tmr-rm-sale-form', function (e) {
        e.preventDefault();
        var $form = $(this);
        var lines = [];
        var ok = true;
        $('#tmr-rm-sale-lines .tmr-fin-sale-line').each(function () {
            var $l = $(this);
            var qty = parseInt($l.find('.tmr-fin-sale-line__qty').val(), 10) || 0;
            if (!$l.data('product') || !$l.data('size') || qty <= 0) { ok = false; return false; }
            lines.push({ product_id: $l.data('product'), size: $l.data('size'), qty: qty, price: num($l.find('.tmr-fin-sale-line__price').val()) });
        });
        if (!ok || !lines.length) {
            TMRPanel.toast(T.pickAll, true);
            return;
        }

        var $btn = $form.find('[type="submit"]');
        busy($btn, true);
        TMRPanel.call('tmr_rm_sale', {
            lines: JSON.stringify(lines),
            customer_name: $form.find('[name="customer_name"]').val(),
            customer_phone: $form.find('[name="customer_phone"]').val(),
            discount: $form.find('[name="discount"]').val(),
            date: $form.find('[name="date"]').val(),
            method: $form.find('[name="method"]:checked').val()
        }, function (d) {
            busy($btn, false);
            $('#tmr-rm-sale-modal').data('reload', true);
            $form.hide();
            $form.after('<div class="tmr-modal-body tmr-fin-sale-done">'
                + '<div class="tmr-fin-sale-done__icon">✓</div>'
                + '<p class="tmr-fin-sale-done__text">' + esc(String(T.saleSaved).replace('%s', d.sale_no)) + '</p>'
                + '<div class="tmr-fin-sale-done__actions">'
                + '<a class="tmr-btn-add" target="_blank" rel="noopener" href="' + esc(d.print_url) + '">' + esc(T.printReceipt) + '</a>'
                + '<button type="button" class="tmr-btn-outline tmr-fin-sale-again">' + esc(T.newSale) + '</button>'
                + '<button type="button" class="tmr-btn-outline tmr-fin-sale-finish">' + esc(T.done) + '</button>'
                + '</div></div>');
        }, function (msg) {
            busy($btn, false);
            TMRPanel.toast(msg, true);
        });
    });

    // After a sale the stock numbers on the page are stale, so closing the
    // modal (or starting another sale) reloads to pick up fresh stock.
    $(document).on('click', '.tmr-fin-sale-finish, .tmr-fin-sale-again', function () {
        if ($(this).hasClass('tmr-fin-sale-again')) {
            try { window.sessionStorage.setItem('tmrOpenSale', '1'); } catch (err) { /* private mode */ }
        }
        window.location.reload();
    });

    $(document).on('click', '#tmr-rm-sale-modal', function (e) {
        var closing = e.target === this || $(e.target).closest('.tmr-modal-close').length;
        if (closing && $(this).data('reload')) { window.location.reload(); }
    });

    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && $('#tmr-rm-sale-modal').data('reload')) { window.location.reload(); }
    });

    $(function () {
        var again = null;
        try { again = window.sessionStorage.getItem('tmrOpenSale'); window.sessionStorage.removeItem('tmrOpenSale'); } catch (err) { /* private mode */ }
        if (again && $('#tmr-rm-new-sale').length) { $('#tmr-rm-new-sale').trigger('click'); }
    });

    $(document).on('click', '.tmr-rm-delete-txn', function () {
        if (!TMRPanel.confirmDelete(T.confirmDelete)) { return; }
        TMRPanel.call('tmr_rm_delete_txn', { id: $(this).data('id') }, function () {
            reloadWith(T.deleted);
        }, function (msg) { TMRPanel.toast(msg, true); });
    });

    /* ------------------------------------------------------------------ */
    /* PortPOS settings                                                     */
    /* ------------------------------------------------------------------ */

    $(document).on('submit', '#tmr-portpos-form', function (e) {
        e.preventDefault();
        var $form = $(this);
        var $btn = $form.find('[type="submit"]');
        busy($btn, true);
        TMRPanel.call('tmr_portpos_save', $form.serialize(), function (d) {
            busy($btn, false);
            $('#tmr-portpos-state-badge').toggleClass('tmr-badge-green', !!d.enabled).toggleClass('tmr-badge-gray', !d.enabled)
                .text(d.enabled ? T.on : T.off);
            $('#tmr-portpos-msg').stop(true, true).css('display', 'inline-flex').hide().fadeIn(150).delay(1800).fadeOut(400);
        }, function (msg) {
            busy($btn, false);
            TMRPanel.toast(msg, true);
        });
    });
})(jQuery);
