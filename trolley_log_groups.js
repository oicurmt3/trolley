/**
 * Collapse a re-report chain into one trolley row, dated by the latest report.
 */
(function (global) {
    'use strict';

    function logTime(log) {
        var value = log && (log.serverTimestampUTC || log.timestamp);
        var time = value ? new Date(value).getTime() : 0;
        return isNaN(time) ? 0 : time;
    }

    function groupTrolleyLogs(logs) {
        if (!Array.isArray(logs)) {
            return [];
        }
        var groups = new Map();
        logs.forEach(function (log) {
            if (!log || typeof log !== 'object') {
                return;
            }
            var id = Number(log.id) || 0;
            var parent = Number(log.originalReportId) || 0;
            var rootId = parent > 0 ? parent : id;
            if (!rootId) {
                return;
            }
            if (!groups.has(rootId)) {
                groups.set(rootId, []);
            }
            groups.get(rootId).push(log);
        });

        var grouped = [];
        groups.forEach(function (members, rootId) {
            members.sort(function (a, b) {
                return logTime(a) - logTime(b);
            });
            var original = members.find(function (member) {
                return Number(member.id) === rootId;
            }) || members[0];
            var latest = members[members.length - 1];
            var row = Object.assign({}, original);
            var notified = [];
            var notifiedLga = false;
            members.forEach(function (member) {
                (Array.isArray(member.notifiedBrands) ? member.notifiedBrands : []).forEach(function (name) {
                    if (notified.indexOf(name) === -1) {
                        notified.push(name);
                    }
                });
                if (member.notifiedLga) {
                    notifiedLga = true;
                }
            });
            row.id = rootId;
            row.originalReportId = null;
            row.reportCount = members.length;
            row.reportedAt = members.map(function (member) {
                return member.serverTimestampUTC || member.timestamp;
            }).filter(Boolean);
            row.chain = members.map(function (member) {
                return {
                    id: member.id,
                    originalReportId: member.originalReportId || null,
                    timestamp: member.timestamp || null,
                    serverTimestampUTC: member.serverTimestampUTC || null,
                    conditions: member.conditions || null,
                    comments: member.comments || null,
                    notifiedBrands: Array.isArray(member.notifiedBrands) ? member.notifiedBrands : [],
                    notifiedLga: !!member.notifiedLga,
                    lgaName: member.lgaName || null
                };
            });
            row.serverTimestampUTC = latest.serverTimestampUTC || latest.timestamp || row.serverTimestampUTC;
            row.timestamp = latest.timestamp || row.timestamp;
            if (original.notifiedBrands || notified.length) {
                row.notifiedBrands = notified;
            }
            row.notifiedLga = notifiedLga || !!original.notifiedLga;
            grouped.push(row);
        });

        grouped.sort(function (a, b) {
            return logTime(b) - logTime(a);
        });
        return grouped;
    }

    function appendReportCountBadge(button, count) {
        var n = Number(count) || 1;
        if (!button || n < 2) {
            return;
        }
        button.classList.add('has-report-count');
        var badge = document.createElement('span');
        badge.className = 'report-count-badge';
        badge.textContent = String(n);
        badge.setAttribute('aria-label', n + ' reports');
        button.appendChild(badge);
    }

    global.groupTrolleyLogs = groupTrolleyLogs;
    global.appendReportCountBadge = appendReportCountBadge;
})(typeof window !== 'undefined' ? window : this);
