(function () {
    'use strict';

    var root = document.querySelector('.dashboard-page');
    var dataEl = document.getElementById('dashboard-data');
    if (!root || !dataEl) return;

    var DATA = {};
    try {
        DATA = JSON.parse(dataEl.textContent || '{}');
    } catch (err) {
        console.warn('[dashboard.js] Data dashboard tidak valid:', err);
        return;
    }

    var bookings = DATA.bookings || {};
    var bookingOrder = Array.isArray(DATA.booking_order) ? DATA.booking_order.slice() : [];
    var todayClasses = Array.isArray(DATA.today_classes) ? DATA.today_classes.slice() : [];
    var statusLabels = DATA.statusLabels || { check: 'Check', pending: 'Pending', confirmed: 'Confirmed', rejected: 'Rejected' };
    var PER_PAGE = DATA.perPage || 6;
    var fetchUrl = root.getAttribute('data-fetch-endpoint') || '';
    var attendanceUrl = root.getAttribute('data-attendance-endpoint') || '';
    var deleteUrl = root.getAttribute('data-delete-endpoint') || '';
    var TODAY_ISO = root.getAttribute('data-today') || new Date().toISOString().slice(0, 10);

    var MONTHS_ID = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    var STORAGE_ATTENDANCE_KEY = 'sooma_dummy_attendance_v1';
    var STORAGE_DELETED_KEY = 'sooma_dummy_deleted_v1';

    function $(id) { return document.getElementById(id); }

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function (m) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
        });
    }

    function formatIsoDate(iso) {
        var p = (iso || '').split('-');
        if (p.length !== 3) return iso;
        return parseInt(p[2], 10) + ' ' + MONTHS_ID[parseInt(p[1], 10) - 1] + ' ' + p[0];
    }

    function parseItemStartTs(item) {
        if (!item) return 0;
        if (item.start_ts && Number(item.start_ts) > 0) {
            return Number(item.start_ts);
        }
        var dateIso = String(item.date_iso || '');
        var startTime = String(item.start_time || '');
        if (!startTime) {
            var rawSched = String(item.schedule || item.date_table || '');
            var match = rawSched.match(/(\d{2}):(\d{2})\s*-\s*\d{2}:\d{2}/);
            if (match) startTime = match[1] + ':' + match[2];
        }
        if (dateIso && startTime) {
            var parsed = Date.parse(dateIso + 'T' + startTime + ':00+07:00');
            if (!isNaN(parsed)) return Math.floor(parsed / 1000);
        }
        return 0;
    }

    function isWithinCheckInWindow(item, nowSec) {
        var startTs = parseItemStartTs(item);
        if (!startTs) return false;
        var diff = startTs - nowSec;
        return diff <= 3600 && diff >= -1800;
    }

    function formatUpcomingHours(diffSeconds) {
        var totalMins = Math.max(1, Math.ceil(diffSeconds / 60));
        var hours = Math.floor(totalMins / 60);
        var mins = totalMins % 60;

        if (hours >= 1 && mins === 0) {
            return hours === 1 ? 'Upcoming in 1 hour' : 'Upcoming in ' + hours + ' hours';
        }
        if (hours >= 1) {
            var hLabel = hours === 1 ? '1 hr' : hours + ' hrs';
            return 'Upcoming in ' + hLabel + ' ' + mins + ' mins';
        }
        return 'Upcoming in ' + mins + ' mins';
    }

    function readStorageMap(key) {
        try {
            var raw = window.localStorage.getItem(key);
            return raw ? JSON.parse(raw) : {};
        } catch (e) {
            return {};
        }
    }

    function writeStorageMap(key, map) {
        try {
            window.localStorage.setItem(key, JSON.stringify(map));
        } catch (e) { }
    }

    function injectDummyBookingsIfNeeded() {
        var deletedMap = readStorageMap(STORAGE_DELETED_KEY);
        var attendanceMap = readStorageMap(STORAGE_ATTENDANCE_KEY);

        Object.keys(deletedMap).forEach(function (delId) {
            if (deletedMap[delId]) {
                delete bookings[delId];
                bookingOrder = bookingOrder.filter(function (bid) { return String(bid) !== String(delId); });
            }
        });

        var hasConfirmedToday = Object.keys(bookings).some(function (id) {
            var b = bookings[id];
            return b && String(b.status || '').toLowerCase() === 'confirmed' && String(b.date_iso || '') === TODAY_ISO;
        });

        if (!hasConfirmedToday) {
            var todayLabel = formatIsoDate(TODAY_ISO);
            var dummies = [
                {
                    id: 'dummy-101',
                    display_id: '#BK-2401',
                    name: 'Nadia Larasati',
                    class_name: 'Reformer Pilates',
                    level: 'Beginner',
                    class_level: 'Reformer Pilates — Beginner',
                    class_type: 'Regular',
                    date_iso: TODAY_ISO,
                    start_time: '08:00',
                    end_time: '09:00',
                    date_table: todayLabel + '<br><small>08:00 - 09:00</small>',
                    schedule: todayLabel + ' • 08:00 - 09:00 WIB',
                    medical: 'Lower back sensitivity',
                    coach: 'Coach Clara',
                    status: 'confirmed',
                    is_attended: true,
                    is_dummy: true
                },
                {
                    id: 'dummy-102',
                    display_id: '#BK-2402',
                    name: 'Alya Putri Maharani',
                    class_name: 'Mat Pilates',
                    level: 'Intermediate',
                    class_level: 'Mat Pilates — Intermediate',
                    class_type: 'Regular',
                    date_iso: TODAY_ISO,
                    start_time: '09:30',
                    end_time: '10:30',
                    date_table: todayLabel + '<br><small>09:30 - 10:30</small>',
                    schedule: todayLabel + ' • 09:30 - 10:30 WIB',
                    medical: 'None',
                    coach: 'Coach Maya',
                    status: 'confirmed',
                    is_attended: false,
                    is_dummy: true
                },
                {
                    id: 'dummy-103',
                    display_id: '#BK-2403',
                    name: 'Keiko Wijaya',
                    class_name: 'Private Apparatus',
                    level: 'All Levels',
                    class_level: 'Private Apparatus — All Levels',
                    class_type: 'Private',
                    is_accepted: true,
                    date_iso: TODAY_ISO,
                    start_time: '11:00',
                    end_time: '12:00',
                    date_table: todayLabel + '<br><small>11:00 - 12:00</small>',
                    schedule: todayLabel + ' • 11:00 - 12:00 WIB',
                    medical: 'Post-natal recovery',
                    coach: 'Coach Clara',
                    status: 'confirmed',
                    is_attended: false,
                    is_rescheduled: true,
                    original_date_label: '07 Des 2026',
                    is_dummy: true
                },
                {
                    id: 'dummy-104',
                    display_id: '#BK-2404',
                    name: 'Rania Kusuma',
                    class_name: 'Barre Sculpt',
                    level: 'Beginner',
                    class_level: 'Barre Sculpt — Beginner',
                    class_type: 'Regular',
                    date_iso: TODAY_ISO,
                    start_time: '16:00',
                    end_time: '17:00',
                    date_table: todayLabel + '<br><small>16:00 - 17:00</small>',
                    schedule: todayLabel + ' • 16:00 - 17:00 WIB',
                    medical: 'Mild left knee pain',
                    coach: 'Coach Sinta',
                    status: 'confirmed',
                    is_attended: false,
                    is_dummy: true
                },
                {
                    id: 'dummy-105',
                    display_id: '#BK-2405',
                    name: 'Salsabila Azzahra',
                    class_name: 'Reformer Flow',
                    level: 'Intermediate',
                    class_level: 'Reformer Flow — Intermediate',
                    class_type: 'Regular',
                    date_iso: TODAY_ISO,
                    start_time: '18:30',
                    end_time: '19:30',
                    date_table: todayLabel + '<br><small>18:30 - 19:30</small>',
                    schedule: todayLabel + ' • 18:30 - 19:30 WIB',
                    medical: 'None',
                    coach: 'Coach Maya',
                    status: 'confirmed',
                    is_attended: false,
                    is_dummy: true
                }
            ];

            dummies.forEach(function (d) {
                if (deletedMap[d.id]) return;
                d.start_ts = parseItemStartTs(d);
                bookings[d.id] = d;
                if (bookingOrder.indexOf(d.id) === -1) {
                    bookingOrder.push(d.id);
                }
            });
        }

        Object.keys(bookings).forEach(function (id) {
            if (!bookings[id].start_ts) {
                bookings[id].start_ts = parseItemStartTs(bookings[id]);
            }
            if (Object.prototype.hasOwnProperty.call(attendanceMap, id)) {
                bookings[id].is_attended = Boolean(attendanceMap[id]);
                bookings[id].attended = Boolean(attendanceMap[id]);
            }
        });
    }

    function isAttendedItem(b) {
        if (!b) return false;
        var raw = b.is_attended !== undefined ? b.is_attended : b.attended;
        return raw === true || raw === 't' || raw === 'true' || raw === 1 || raw === '1';
    }

    function isConfirmedItem(b) {
        return b && String(b.status || '').trim().toLowerCase() === 'confirmed';
    }

    function isPrivateAccepted(b) {
        if (!b) return false;
        var idStr = String(b.id || '');
        var isPrivateReq = Boolean(b.is_private_request) || idStr.indexOf('req-') === 0;
        var reqStatus = String(b.private_status || b.booking_status || b.request_status || b.approval_status || '').trim().toLowerCase();

        if (
            reqStatus === 'accepted' ||
            reqStatus === 'approved' ||
            reqStatus === 'confirmed' ||
            reqStatus === 'completed' ||
            reqStatus === 'waiting_payment' ||
            reqStatus === 'waiting_verification'
        ) {
            return true;
        }
        if (b.is_accepted || b.private_accepted) {
            return true;
        }
        if (!isPrivateReq && idStr !== '') {
            return true;
        }
        return isConfirmedItem(b);
    }

    function renderClassTypeCell(b) {
        var rawType = String((b && (b.class_type || b.type_class || b.type)) || 'Regular').trim() || 'Regular';
        if (rawType.toLowerCase() === 'private') {
            if (isPrivateAccepted(b)) {
                return '<span class="class-type-text" title="Private class (Accepted)">Private</span>';
            }
            return '<span class="class-type-text class-type-text--pending" title="Private class (Waiting for approval)">' +
                '<span>Private</span>' +
                '<i class="ph-bold ph-clock-countdown class-type-text__icon" aria-hidden="true"></i>' +
                '</span>';
        }
        return escapeHtml(rawType.charAt(0).toUpperCase() + rawType.slice(1).toLowerCase());
    }

    function renderDateCell(b) {
        var html = String((b && b.date_table) || '');
        var isResched = Boolean(b && (b.is_rescheduled === true || b.is_rescheduled === 't' || b.is_rescheduled === 1));
        if (isResched && html.indexOf('rescheduled-tag') === -1) {
            var origTitle = b.original_date_label ? ' title="Initial booking: ' + escapeHtml(b.original_date_label) + '"' : '';
            html += '<br><span class="rescheduled-tag"' + origTitle + '>&#8635; Rescheduled</span>';
        }
        return html;
    }

    function renderAttendanceCell(b, canCheckIn) {
        var attended = isAttendedItem(b);
        var disabledAttr = canCheckIn ? '' : ' disabled';
        var disabledCls = canCheckIn ? '' : ' is-disabled';
        var titleAttr = canCheckIn ? '' : ' title="Check-in is only open from 1 hour before until 30 minutes after class starts"';

        return '<label class="attendance-check' + (attended ? ' is-checked' : '') + disabledCls + '"' + titleAttr + '>' +
            '<input type="checkbox" class="attendance-check__input js-toggle-attendance" data-id="' + escapeHtml(b.id) + '"' + (attended ? ' checked' : '') + disabledAttr + '>' +
            '<span class="attendance-check__box" aria-hidden="true"><i class="ph-bold ph-check"></i></span>' +
            '<span class="attendance-check__label">' + (attended ? 'Present' : 'Check In') + '</span>' +
            '</label>';
    }

    function formatRupiah(value) {
        return 'Rp ' + Math.round(value).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function getSortedBookingIds(map, order) {
        if (Array.isArray(order) && order.length) {
            var seen = {};
            var ordered = [];
            order.forEach(function (id) {
                var key = String(id);
                if (map && Object.prototype.hasOwnProperty.call(map, key) && !seen[key]) {
                    seen[key] = true;
                    ordered.push(key);
                }
            });
            Object.keys(map || {}).forEach(function (key) {
                if (!seen[key]) ordered.push(key);
            });
            return ordered;
        }

        return Object.keys(map || {}).sort(function (a, b) {
            var numA = Number(a);
            var numB = Number(b);
            if (!isNaN(numA) && !isNaN(numB)) {
                return numB - numA;
            }
            return String(b).localeCompare(String(a));
        });
    }

    var toastTimer = null;
    function toast(message, isError) {
        var el = $('dashToast');
        if (!el) return;
        el.textContent = message;
        el.classList.toggle('is-error', !!isError);
        el.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { el.hidden = true; }, 3500);
    }

    function postToEndpoint(url, fields) {
        if (!url) return Promise.resolve({ success: false, fallbackDummy: true });

        var body = new FormData();
        Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
        body.append('csrf_token', DATA.csrf || '');

        return fetch(url, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (res) {
                if (res.status === 404 || res.status === 405) {
                    return { success: false, fallbackDummy: true };
                }
                return res.json().catch(function () {
                    return { success: res.ok, message: res.ok ? '' : 'HTTP ' + res.status };
                }).then(function (json) {
                    if (!res.ok) json.success = false;
                    return json;
                });
            })
            .catch(function () {
                return { success: false, fallbackDummy: true };
            });
    }

    /* ======================== CHART ======================== */
    var monthSelect = $('salesMonth');
    var canvas = $('salesChart');
    var chart = null;

    function compactRupiah(v) {
        if (v >= 1000000) return (v / 1000000).toString().replace('.', ',') + 'jt';
        if (v >= 1000) return (v / 1000) + 'rb';
        return String(v);
    }

    function seriesFor(month) {
        var info = (DATA.chart && DATA.chart.months && DATA.chart.months[month]) || { days: 0, values: [] };
        var bookingValues = Array.isArray(info.bookings) ? info.bookings : (info.values || []);
        var packageValues = Array.isArray(info.packages)
            ? info.packages
            : bookingValues.map(function (v, idx) {
                return Math.round(v * (0.45 + ((idx % 3) * 0.1)));
            });

        var len = Math.max(bookingValues.length, packageValues.length);
        var labels = [];
        for (var d = 1; d <= len; d++) labels.push(String(d));

        return {
            labels: labels,
            bookings: bookingValues,
            packages: packageValues
        };
    }

    function peakIndex(values) {
        var idx = 0;
        for (var i = 1; i < values.length; i++) if (values[i] > values[idx]) idx = i;
        return idx;
    }

    var peakLabelPlugin = {
        id: 'peakLabel',
        afterDatasetsDraw: function (c) {
            if (c.tooltip && c.tooltip.getActiveElements().length) return;
            var meta = c.getDatasetMeta(0);
            var values = c.data.datasets[0].data;
            if (!meta || !meta.data.length || !values.length) return;

            var i = peakIndex(values);
            var pt = meta.data[i];
            var ctx = c.ctx;
            var text = formatRupiah(values[i]);

            ctx.save();
            ctx.font = '700 12px Montserrat, sans-serif';
            var w = ctx.measureText(text).width + 20;
            var h = 24;
            var x = Math.min(Math.max(pt.x - w / 2, c.chartArea.left), c.chartArea.right - w);
            var y = pt.y - h - 12;

            ctx.fillStyle = '#4379ee';
            ctx.beginPath();
            if (ctx.roundRect) { ctx.roundRect(x, y, w, h, 4); } else { ctx.rect(x, y, w, h); }
            ctx.fill();

            ctx.beginPath();
            ctx.moveTo(pt.x - 5, y + h);
            ctx.lineTo(pt.x + 5, y + h);
            ctx.lineTo(pt.x, y + h + 6);
            ctx.closePath();
            ctx.fill();

            ctx.fillStyle = '#fff';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(text, x + w / 2, y + h / 2 + 1);
            ctx.restore();
        }
    };

    function initChart() {
        if (!canvas) return;
        if (typeof window.Chart === 'undefined') {
            var fb = $('chartFallback');
            if (fb) fb.hidden = false;
            canvas.hidden = true;
            return;
        }

        var month = monthSelect ? monthSelect.value : DATA.chart.default;
        var series = seriesFor(month);
        var ctx = canvas.getContext('2d');

        var gradientBlue = ctx.createLinearGradient(0, 0, 0, 300);
        gradientBlue.addColorStop(0, 'rgba(67, 121, 238, 0.28)');
        gradientBlue.addColorStop(1, 'rgba(67, 121, 238, 0)');

        var gradientOrange = ctx.createLinearGradient(0, 0, 0, 300);
        gradientOrange.addColorStop(0, 'rgba(249, 115, 22, 0.24)');
        gradientOrange.addColorStop(1, 'rgba(249, 115, 22, 0)');

        chart = new window.Chart(ctx, {
            type: 'line',
            data: {
                labels: series.labels,
                datasets: [
                    {
                        label: 'Booking Income',
                        data: series.bookings,
                        borderColor: '#4379ee',
                        borderWidth: 2,
                        backgroundColor: gradientBlue,
                        fill: true,
                        tension: 0.25,
                        pointBackgroundColor: '#4379ee',
                        pointRadius: function (c) { return c.dataIndex === peakIndex(c.dataset.data) ? 4 : 0; },
                        pointHoverRadius: 5,
                        pointHitRadius: 12
                    },
                    {
                        label: 'Packages Income',
                        data: series.packages,
                        borderColor: '#f97316',
                        borderWidth: 2,
                        backgroundColor: gradientOrange,
                        fill: true,
                        tension: 0.25,
                        pointBackgroundColor: '#f97316',
                        pointRadius: 0,
                        pointHoverRadius: 5,
                        pointHitRadius: 12
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', axis: 'x', intersect: false },
                layout: { padding: { top: 34, right: 4 } },
                animation: { duration: 450 },
                plugins: {
                    legend: {
                        display: true,
                        position: 'top',
                        align: 'end',
                        labels: {
                            usePointStyle: true,
                            boxWidth: 8,
                            font: { family: 'Montserrat, sans-serif', weight: '600', size: 12 }
                        }
                    },
                    tooltip: {
                        backgroundColor: '#202224',
                        titleColor: '#fff',
                        bodyColor: '#fff',
                        titleFont: { family: 'Montserrat, sans-serif', weight: '600', size: 11 },
                        bodyFont: { family: 'Montserrat, sans-serif', weight: '700', size: 13 },
                        padding: 10,
                        cornerRadius: 6,
                        displayColors: true,
                        callbacks: {
                            title: function (items) {
                                return items.length ? items[0].label + ' ' + monthSelect.value : '';
                            },
                            label: function (item) {
                                return item.dataset.label + ': ' + formatRupiah(item.parsed.y);
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        border: { display: false },
                        ticks: {
                            color: 'rgba(43, 48, 52, 0.4)',
                            font: { family: 'Montserrat, sans-serif', weight: '600', size: 12 },
                            maxRotation: 0,
                            autoSkipPadding: 14
                        }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: 'rgba(43, 48, 52, 0.08)' },
                        border: { display: false },
                        ticks: {
                            color: 'rgba(43, 48, 52, 0.4)',
                            font: { family: 'Montserrat, sans-serif', weight: '600', size: 12 },
                            maxTicksLimit: 6,
                            callback: function (v) { return compactRupiah(v); }
                        }
                    }
                }
            },
            plugins: [peakLabelPlugin]
        });
    }

    function updateChart(silent) {
        if (!chart || !monthSelect) return;
        var series = seriesFor(monthSelect.value);
        chart.data.labels = series.labels;
        chart.data.datasets[0].data = series.bookings;
        chart.data.datasets[1].data = series.packages;
        chart.update(silent ? 'none' : undefined);
    }

    if (monthSelect) {
        monthSelect.addEventListener('change', function () { updateChart(false); });
    }

    /* ======================== DAILY ATTENDANCE & UPCOMING CLASSES ======================== */
    var tbody = $('bookingsBody');
    var emptyRow = $('bookingsEmpty');
    var upcomingBody = $('upcomingClassesBody');
    var upcomingEmpty = $('upcomingEmpty');
    var upcomingSubtitle = $('upcomingSubtitle');
    var upcomingTotalCount = $('upcomingTotalCount');

    var searchInput = $('filterSearch');
    var dateInput = $('filterDate');
    var dateText = $('filterDateText');
    var dateClear = $('filterDateClear');
    var attendanceSel = $('filterAttendance');
    var pageNumbers = $('pageNumbers');
    var pagePrev = $('pagePrev');
    var pageNext = $('pageNext');
    var pagination = $('pagination');
    var scheduleDateLabel = $('scheduleDateLabel');
    var attendedCountEl = $('attendedCount');
    var totalDailyCountEl = $('totalDailyCount');

    var state = { q: '', date: TODAY_ISO, attendance: '', page: 1 };

    function allRows() {
        return tbody ? Array.prototype.slice.call(tbody.querySelectorAll('tr[data-id]')) : [];
    }

    function matchesDateAndConfirmed(row) {
        if (row.getAttribute('data-status') !== 'confirmed') return false;
        var rowDate = row.getAttribute('data-date') || '';
        if (state.date && rowDate !== state.date) return false;

        if (state.date === TODAY_ISO) {
            var id = row.getAttribute('data-id');
            var item = bookings[id] || {
                date_iso: rowDate,
                start_ts: Number(row.getAttribute('data-start-ts') || 0)
            };
            var nowSec = Math.floor(Date.now() / 1000);
            if (!isWithinCheckInWindow(item, nowSec)) {
                return false;
            }
        }
        return true;
    }

    function matches(row) {
        if (!matchesDateAndConfirmed(row)) return false;

        if (state.attendance === 'present' && row.getAttribute('data-attended') !== '1') return false;
        if (state.attendance === 'absent' && row.getAttribute('data-attended') === '1') return false;

        if (state.q) {
            var id = row.getAttribute('data-id').toLowerCase();
            var item = bookings[row.getAttribute('data-id')];
            var disp = item && item.display_id ? item.display_id.toLowerCase().replace(/^#/, '') : '';
            var name = row.getAttribute('data-name') || '';
            if (id.indexOf(state.q) === -1 && disp.indexOf(state.q) === -1 && name.indexOf(state.q) === -1) return false;
        }
        return true;
    }

    function updateDailyStats(rows) {
        var dailyRows = rows.filter(matchesDateAndConfirmed);
        var presentCount = dailyRows.filter(function (r) {
            return r.getAttribute('data-attended') === '1';
        }).length;

        if (attendedCountEl) attendedCountEl.textContent = String(presentCount);
        if (totalDailyCountEl) totalDailyCountEl.textContent = String(dailyRows.length);

        if (scheduleDateLabel) {
            if (!state.date) {
                scheduleDateLabel.textContent = 'All confirmed customer schedules';
            } else if (state.date === TODAY_ISO) {
                scheduleDateLabel.textContent = 'Active check-in window for today (' + formatIsoDate(state.date) + ') — 1 hr before to 30 mins after start';
            } else {
                scheduleDateLabel.textContent = 'Confirmed customers scheduled for ' + formatIsoDate(state.date);
            }
        }
    }

    function pageList(current, total) {
        if (total <= 5) {
            var all = [];
            for (var i = 1; i <= total; i++) all.push(i);
            return all;
        }
        var set = {};
        [1, 2, current - 1, current, current + 1, total].forEach(function (n) {
            if (n >= 1 && n <= total) set[n] = true;
        });
        var nums = Object.keys(set).map(Number).sort(function (a, b) { return a - b; });
        var out = [];
        nums.forEach(function (n, idx) {
            if (idx && n - nums[idx - 1] > 1) out.push('…');
            out.push(n);
        });
        return out;
    }

    function renderPagination(totalPages) {
        if (!pageNumbers) return;
        pageNumbers.textContent = '';

        pageList(state.page, totalPages).forEach(function (item) {
            if (item === '…') {
                var dots = document.createElement('span');
                dots.className = 'page-ellipsis';
                dots.textContent = '…';
                pageNumbers.appendChild(dots);
                return;
            }
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'page-btn' + (item === state.page ? ' is-current' : '');
            btn.textContent = String(item);
            btn.setAttribute('data-page', String(item));
            btn.setAttribute('aria-label', 'Page ' + item);
            if (item === state.page) btn.setAttribute('aria-current', 'page');
            pageNumbers.appendChild(btn);
        });

        if (pagePrev) pagePrev.disabled = state.page <= 1;
        if (pageNext) pageNext.disabled = state.page >= totalPages;
    }

    function render() {
        var rows = allRows();
        updateDailyStats(rows);

        var filtered = rows.filter(matches);
        var totalPages = Math.max(1, Math.ceil(filtered.length / PER_PAGE));
        state.page = Math.min(Math.max(state.page, 1), totalPages);

        var start = (state.page - 1) * PER_PAGE;
        var visible = filtered.slice(start, start + PER_PAGE);

        rows.forEach(function (row) {
            row.hidden = visible.indexOf(row) === -1;
            row.classList.remove('is-last-visible');
        });
        if (visible.length) visible[visible.length - 1].classList.add('is-last-visible');

        if (emptyRow) emptyRow.hidden = filtered.length > 0;
        if (pagination) pagination.hidden = filtered.length === 0;

        renderPagination(totalPages);
    }

    function getTodayClassPool() {
        if (Array.isArray(todayClasses) && todayClasses.length > 0) {
            return todayClasses.slice();
        }
        var map = {};
        var list = [];
        getSortedBookingIds(bookings, bookingOrder).forEach(function (id) {
            var b = bookings[id];
            if (!b || String(b.date_iso || '') !== TODAY_ISO) return;
            var key = [b.class_name, b.level, b.class_type, b.start_time, b.coach].join('|');
            if (map[key]) return;
            map[key] = true;
            list.push({
                class_name: b.class_name,
                level: b.level,
                class_type: b.class_type || 'Regular',
                date_iso: b.date_iso,
                start_time: b.start_time,
                end_time: b.end_time,
                start_ts: parseItemStartTs(b),
                date_table: b.date_table,
                coach: b.coach || '-'
            });
        });
        list.sort(function (a, b) {
            return parseItemStartTs(a) - parseItemStartTs(b);
        });
        return list;
    }

    function renderUpcomingClasses() {
        if (!upcomingBody) return;

        var nowSec = Math.floor(Date.now() / 1000);
        var pool = getTodayClassPool();
        var upcoming = pool.filter(function (cls) {
            var startTs = parseItemStartTs(cls);
            return (startTs - nowSec) > 3600;
        });

        Array.prototype.slice.call(upcomingBody.querySelectorAll('tr:not(#upcomingEmpty)')).forEach(function (r) {
            r.remove();
        });

        if (upcomingSubtitle) {
            upcomingSubtitle.textContent = 'Remaining classes scheduled for today (' + formatIsoDate(TODAY_ISO) + ')';
        }
        if (upcomingTotalCount) {
            upcomingTotalCount.textContent = String(upcoming.length);
        }

        if (upcoming.length === 0) {
            if (upcomingEmpty) upcomingEmpty.hidden = false;
            return;
        }

        if (upcomingEmpty) upcomingEmpty.hidden = true;

        var fragment = document.createDocumentFragment();
        upcoming.forEach(function (cls, idx) {
            var startTs = parseItemStartTs(cls);
            var diffSec = startTs - nowSec;
            var rawType = String(cls.class_type || 'Regular').trim() || 'Regular';
            var typeLabel = rawType.charAt(0).toUpperCase() + rawType.slice(1).toLowerCase();

            var tr = document.createElement('tr');
            tr.className = 'js-upcoming-row' + (idx === upcoming.length - 1 ? ' is-last-visible' : '');

            tr.innerHTML =
                '<td>' + escapeHtml(cls.class_name) + '<br>' + escapeHtml(cls.level) + '</td>' +
                '<td>' + escapeHtml(typeLabel) + '</td>' +
                '<td>' + String(cls.date_table || '') + '</td>' +
                '<td>' + escapeHtml(cls.coach || '-') + '</td>' +
                '<td><span class="upcoming-badge"><i class="ph-bold ph-clock" aria-hidden="true"></i><span>' +
                escapeHtml(formatUpcomingHours(diffSec)) +
                '</span></span></td>';

            fragment.appendChild(tr);
        });

        upcomingBody.insertBefore(fragment, upcomingEmpty);
    }

    function resetPageAndRender() {
        state.page = 1;
        render();
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            state.q = searchInput.value.trim().toLowerCase().replace(/^#/, '');
            resetPageAndRender();
        });
    }

    if (attendanceSel) {
        attendanceSel.addEventListener('change', function () {
            state.attendance = attendanceSel.value;
            attendanceSel.parentNode.classList.toggle('is-active', !!state.attendance);
            resetPageAndRender();
        });
    }

    function syncDateUI() {
        if (dateInput) dateInput.value = state.date;
        if (dateText) {
            if (!state.date) {
                dateText.textContent = 'All Dates';
            } else if (state.date === TODAY_ISO) {
                dateText.textContent = 'Today (' + formatIsoDate(state.date) + ')';
            } else {
                dateText.textContent = formatIsoDate(state.date);
            }
        }
        if (dateClear) dateClear.hidden = !state.date;
        if (dateInput && dateInput.parentNode) dateInput.parentNode.classList.toggle('is-active', !!state.date);
    }

    function setDate(iso) {
        state.date = iso || '';
        syncDateUI();
        resetPageAndRender();
    }

    if (dateInput) {
        dateInput.addEventListener('change', function () { setDate(dateInput.value); });
        dateInput.addEventListener('click', function () {
            if (typeof dateInput.showPicker === 'function') {
                try { dateInput.showPicker(); } catch (e) { }
            }
        });
    }
    if (dateClear) {
        dateClear.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            setDate(state.date === TODAY_ISO ? '' : TODAY_ISO);
        });
    }

    if (pagePrev) pagePrev.addEventListener('click', function () { state.page--; render(); });
    if (pageNext) pageNext.addEventListener('click', function () { state.page++; render(); });
    if (pageNumbers) {
        pageNumbers.addEventListener('click', function (e) {
            var btn = e.target.closest('.page-btn');
            if (!btn) return;
            state.page = parseInt(btn.getAttribute('data-page'), 10);
            render();
        });
    }

    function applyAttendanceRowState(id, attended) {
        if (bookings[id]) {
            bookings[id].is_attended = attended;
            bookings[id].attended = attended;
        }
        var row = tbody ? tbody.querySelector('tr[data-id="' + id + '"]') : null;
        if (!row) return;

        row.setAttribute('data-attended', attended ? '1' : '0');
        var wrap = row.querySelector('.attendance-check');
        var cb = row.querySelector('.js-toggle-attendance');
        var lbl = row.querySelector('.attendance-check__label');

        if (wrap) wrap.classList.toggle('is-checked', attended);
        if (cb) cb.checked = attended;
        if (lbl) lbl.textContent = attended ? 'Present' : 'Check In';
    }

    function persistDummyAttendance(id, attended) {
        var map = readStorageMap(STORAGE_ATTENDANCE_KEY);
        map[id] = attended;
        writeStorageMap(STORAGE_ATTENDANCE_KEY, map);
    }

    function handleToggleAttendance(checkbox) {
        var id = checkbox.getAttribute('data-id');
        var item = bookings[id];
        if (!item) return;

        var nowSec = Math.floor(Date.now() / 1000);
        if (!isWithinCheckInWindow(item, nowSec)) {
            checkbox.checked = Boolean(isAttendedItem(item));
            toast('Check-in hanya dapat dilakukan mulai 1 jam sebelum kelas dimulai hingga 30 menit setelah kelas dimulai.', true);
            rebuildTableRows();
            render();
            return;
        }

        var nextState = Boolean(checkbox.checked);
        var prevState = !nextState;
        var wrap = checkbox.closest('.attendance-check');

        applyAttendanceRowState(id, nextState);
        render();

        if (item.is_dummy || String(id).indexOf('dummy-') === 0) {
            persistDummyAttendance(id, nextState);
            toast(
                nextState
                    ? item.name + ' (' + (item.display_id || id) + ') marked as Present.'
                    : item.name + ' (' + (item.display_id || id) + ') attendance unchecked.'
            );
            return;
        }

        checkbox.disabled = true;
        if (wrap) wrap.classList.add('is-saving');

        postToEndpoint(attendanceUrl, {
            booking_id: id,
            is_attended: nextState ? '1' : '0'
        }).then(function (res) {
            checkbox.disabled = false;
            if (wrap) wrap.classList.remove('is-saving');

            if (res && res.fallbackDummy) {
                persistDummyAttendance(id, nextState);
                toast(
                    nextState
                        ? item.name + ' (' + (item.display_id || id) + ') marked as Present.'
                        : item.name + ' (' + (item.display_id || id) + ') attendance unchecked.'
                );
                return;
            }

            if (!res || res.success === false) {
                applyAttendanceRowState(id, prevState);
                render();
                toast((res && res.message) || 'Failed to update attendance. Please try again.', true);
                return;
            }

            toast(
                nextState
                    ? item.name + ' (' + (item.display_id || id) + ') marked as Present.'
                    : item.name + ' (' + (item.display_id || id) + ') attendance unchecked.'
            );
            syncDashboard(true);
        });
    }

    var openOverlay = null;
    var lastFocus = null;
    var pressedOnBackdrop = false;

    function openModal(overlay, trigger) {
        if (openOverlay) closeModal(openOverlay, true);

        lastFocus = trigger || document.activeElement;
        var scrollbar = window.innerWidth - document.documentElement.clientWidth;
        if (scrollbar > 0) document.body.style.paddingRight = scrollbar + 'px';
        document.body.classList.add('dash-modal-open');

        overlay.classList.add('is-open');
        overlay.setAttribute('aria-hidden', 'false');
        var body = overlay.querySelector('.dash-modal__body');
        if (body) body.scrollTop = 0;
        overlay.querySelector('.dash-modal').focus({ preventScroll: true });
        openOverlay = overlay;
    }

    function closeModal(overlay, keepFocusState) {
        if (!overlay || !overlay.classList.contains('is-open')) return;
        overlay.classList.remove('is-open');
        overlay.setAttribute('aria-hidden', 'true');
        openOverlay = null;

        if (keepFocusState) return;
        document.body.classList.remove('dash-modal-open');
        document.body.style.paddingRight = '';
        if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus({ preventScroll: true });
    }

    var detailModal = $('detailModal');
    if (detailModal) {
        detailModal.querySelectorAll('[data-close]').forEach(function (btn) {
            btn.addEventListener('click', function () { closeModal(detailModal); });
        });

        detailModal.addEventListener('mousedown', function (e) { pressedOnBackdrop = (e.target === detailModal); });
        detailModal.addEventListener('click', function (e) {
            if (e.target === detailModal && pressedOnBackdrop) closeModal(detailModal);
            pressedOnBackdrop = false;
        });
    }

    document.addEventListener('keydown', function (e) {
        if (!openOverlay) return;
        if (e.key === 'Escape') {
            e.preventDefault();
            closeModal(openOverlay);
        }
    });

    function fillFields(overlay, item) {
        overlay.querySelectorAll('[data-field]').forEach(function (el) {
            var v = item[el.getAttribute('data-field')];
            el.textContent = (v === undefined || v === null) ? '' : v;
        });
    }

    var detailClassType = $('detailClassType');
    var detailAttendance = $('detailAttendance');

    function openDetailModal(id, trigger) {
        var item = bookings[id];
        if (!item || !detailModal) return;

        fillFields(detailModal, item);
        if (detailClassType) {
            detailClassType.innerHTML = renderClassTypeCell(item);
        }
        if (detailAttendance) {
            var attended = isAttendedItem(item);
            detailAttendance.innerHTML = attended
                ? '<span class="attendance-pill attendance-pill--present"><i class="ph-bold ph-check"></i> Present in Studio</span>'
                : '<span class="attendance-pill attendance-pill--absent">Not Arrived Yet</span>';
        }
        openModal(detailModal, trigger);
    }

    function removeRowLocally(id, item) {
        var delMap = readStorageMap(STORAGE_DELETED_KEY);
        delMap[id] = true;
        writeStorageMap(STORAGE_DELETED_KEY, delMap);

        delete bookings[id];
        bookingOrder = bookingOrder.filter(function (bid) { return String(bid) !== String(id); });
        rebuildTableRows();
        render();
        toast((item.display_id || id) + ' deleted.');
    }

    function deleteBooking(id, trigger) {
        var item = bookings[id];
        if (!item) return;
        if (!window.confirm('Delete booking ' + (item.display_id || id) + ' (' + item.name + ')? This cannot be undone.')) return;

        if (item.is_dummy || String(id).indexOf('dummy-') === 0) {
            removeRowLocally(id, item);
            return;
        }

        trigger.disabled = true;
        postToEndpoint(deleteUrl, { booking_id: id }).then(function (res) {
            trigger.disabled = false;
            if (res && res.fallbackDummy) {
                removeRowLocally(id, item);
                return;
            }
            if (!res || res.success === false) {
                toast((res && res.message) || 'Failed to delete the booking. Please try again.', true);
                return;
            }
            removeRowLocally(id, item);
            syncDashboard(true);
        });
    }

    if (tbody) {
        tbody.addEventListener('change', function (e) {
            var cb = e.target.closest('.js-toggle-attendance');
            if (cb) handleToggleAttendance(cb);
        });

        tbody.addEventListener('click', function (e) {
            var viewBtn = e.target.closest('.js-view-detail');
            if (viewBtn) { openDetailModal(viewBtn.getAttribute('data-id'), viewBtn); return; }

            var delBtn = e.target.closest('.js-delete');
            if (delBtn) { deleteBooking(delBtn.getAttribute('data-id'), delBtn); }
        });
    }

    function rebuildTableRows() {
        if (!tbody) return;
        allRows().forEach(function (r) { r.remove(); });

        var nowSec = Math.floor(Date.now() / 1000);
        var fragment = document.createDocumentFragment();
        getSortedBookingIds(bookings, bookingOrder).forEach(function (id) {
            var b = bookings[id];
            if (!isConfirmedItem(b)) return;

            var attended = isAttendedItem(b);
            var startTs = parseItemStartTs(b);
            var canCheckIn = (String(b.date_iso || '') === TODAY_ISO) && isWithinCheckInWindow(b, nowSec);

            var tr = document.createElement('tr');
            tr.setAttribute('data-id', b.id);
            tr.setAttribute('data-name', (b.name || '').toLowerCase());
            tr.setAttribute('data-date', b.date_iso || '');
            tr.setAttribute('data-start-ts', String(startTs));
            tr.setAttribute('data-status', 'confirmed');
            tr.setAttribute('data-attended', attended ? '1' : '0');

            tr.innerHTML =
                '<td>' + escapeHtml(b.display_id || b.id) + '</td>' +
                '<td>' + escapeHtml(b.name) + '</td>' +
                '<td>' + escapeHtml(b.class_name) + '<br>' + escapeHtml(b.level) + '</td>' +
                '<td class="js-class-type-cell">' + renderClassTypeCell(b) + '</td>' +
                '<td>' + renderDateCell(b) + '</td>' +
                '<td>' + escapeHtml(b.medical) + '</td>' +
                '<td>' + renderAttendanceCell(b, canCheckIn) + '</td>' +
                '<td><div class="row-actions">' +
                '<button type="button" class="icon-btn js-view-detail" data-id="' + escapeHtml(b.id) + '" aria-haspopup="dialog" title="View detail"><i class="ph-fill ph-eye" style="font-size: 24px;"></i></button>' +
                '<button type="button" class="icon-btn js-delete" data-id="' + escapeHtml(b.id) + '" title="Delete"><i class="ph-fill ph-trash" style="font-size: 23px;"></i></button>' +
                '</div></td>';

            fragment.appendChild(tr);
        });

        tbody.insertBefore(fragment, emptyRow);
    }

    var lastSnapshot = JSON.stringify({
        kpi: DATA.kpi || {},
        bookings: DATA.bookings || {},
        today_classes: DATA.today_classes || [],
        chart: DATA.chart || {}
    });

    function syncDashboard(force) {
        if (!fetchUrl) return;
        if (!force && (document.hidden || openOverlay)) return;

        fetch(fetchUrl, { credentials: 'same-origin' })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (fresh) {
                if (!fresh || !fresh.bookings) return;

                var snapshot = JSON.stringify({
                    kpi: fresh.kpi || {},
                    bookings: fresh.bookings || {},
                    today_classes: fresh.today_classes || [],
                    chart: fresh.chart || {}
                });
                if (!force && snapshot === lastSnapshot) return;
                lastSnapshot = snapshot;

                if (fresh.statusLabels) {
                    statusLabels = fresh.statusLabels;
                }

                if (fresh.kpi) {
                    Object.keys(fresh.kpi).forEach(function (key) {
                        var card = root.querySelector('[data-kpi-card="' + key + '"]');
                        if (!card) return;
                        var info = fresh.kpi[key];
                        var valEl = card.querySelector('.stat-card__value');
                        var trendEl = card.querySelector('.stat-card__trend');
                        var iconEl = trendEl ? trendEl.querySelector('i') : null;
                        var pctEl = trendEl ? trendEl.querySelector('strong') : null;

                        if (valEl) valEl.textContent = info.value;
                        if (pctEl) pctEl.textContent = info.pct;
                        if (trendEl) {
                            trendEl.classList.remove('stat-card__trend--up', 'stat-card__trend--down');
                            trendEl.classList.add('stat-card__trend--' + info.dir);
                        }
                        if (iconEl) {
                            iconEl.className = 'ph ph-trend-' + info.dir;
                        }
                    });
                }

                if (fresh.chart) {
                    DATA.chart = fresh.chart;
                    updateChart(true);
                }

                bookings = fresh.bookings;
                bookingOrder = Array.isArray(fresh.booking_order) ? fresh.booking_order.slice() : [];
                todayClasses = Array.isArray(fresh.today_classes) ? fresh.today_classes.slice() : [];

                injectDummyBookingsIfNeeded();
                rebuildTableRows();
                render();
                renderUpcomingClasses();
            })
            .catch(function (err) {
                console.warn('[dashboard.js] Auto-update gagal:', err);
            });
    }

    if (fetchUrl) {
        setInterval(function () { syncDashboard(false); }, 8000);
    }

    setInterval(function () {
        rebuildTableRows();
        render();
        renderUpcomingClasses();
    }, 15000);

    injectDummyBookingsIfNeeded();
    initChart();
    syncDateUI();
    rebuildTableRows();
    render();
    renderUpcomingClasses();
})();