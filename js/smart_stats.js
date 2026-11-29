/* SMART Stats listing formatters + widget filters */

var smartListingColMap = null;
var smartListingColIndex = function(colname) {
    if (!smartListingColMap) {
        smartListingColMap = {};
        $('.table thead th').each(function(i) {
            var name = $(this).attr('data-colname');
            if (name) {
                smartListingColMap[name] = i;
            }
        });
    }
    return Object.prototype.hasOwnProperty.call(smartListingColMap, colname)
        ? smartListingColMap[colname]
        : -1;
};

var smartListingCellText = function(row, colname) {
    var idx = smartListingColIndex(colname);
    if (idx < 0) {
        return '';
    }
    return $('td:eq(' + idx + ')', row).text();
};

var smartSetColByName = function(d, name, searchVal) {
    $.each(d.columns, function(index, item) {
        if (item.name == name) {
            d.columns[index].search.value = searchVal;
        }
    });
};

var formatSmartDiskNumber = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var disknum = col.text();
    if (disknum !== '' && disknum != null) {
        col.text('/dev/disk' + disknum);
    }
};

var formatSmartOverallHealth = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var status = col.text();
    // Mark cell so draw callback can append Historical without re-parsing status
    col.attr('data-smart-health', '1');
    if (status == 'PASSED') {
        col.html('<span class="label label-success">' + i18n.t('smart_stats.passed') + '</span>');
    } else if (status == 'UNKNOWN!') {
        col.html('<span class="label label-warning">' + i18n.t('smart_stats.unknown') + '</span>');
    } else if (status == 'FAILED!') {
        col.html('<span class="label label-danger">' + i18n.t('smart_stats.failed') + '</span>');
    } else if (status) {
        col.html('<span class="label label-danger">' + $('<div>').text(status).html() + '</span>');
    } else {
        col.text('');
    }
};

var formatSmartTimestamp = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var checkin = parseInt(col.text(), 10);
    var serialIdx = smartListingColIndex('reportdata.serial_number');
    var serial = serialIdx >= 0 ? $('td:eq(' + serialIdx + ')', row).text() : '';
    // Stash raw values for draw callback (cell text becomes "fromNow")
    $(row).attr('data-smart-ts', checkin > 0 ? String(checkin) : '');
    $(row).attr('data-smart-serial', serial);
    if (!(checkin > 0)) {
        col.text('');
        return;
    }
    var date = new Date(checkin * 1000);
    col.html('<span title="' + date + '">' + moment(date).fromNow() + '</span>');
};

function tipProgressBarHtml(widthPercent, barClass, label) {
    return '<div class="progress">' + '<div class="progress-bar ' + barClass + '" role="progressbar" style="width: ' + widthPercent + '%;">' + label + '</div>' + '</div>';
}

var formatSmartWearUsed = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var wearText = col.text();
    if (wearText === '' || wearText == null) {
        col.text('');
        return;
    }
    var wear = parseFloat(wearText);
    if (isNaN(wear)) {
        col.text('');
        return;
    }
    wear = Math.max(0, Math.min(100, wear));
    var wearCls = wear >= 90 ? 'danger'
        : (wear >= 50 ? 'warning' : (wear >= 20 ? 'info' : 'success'));
    col.html(tipProgressBarHtml(wear, 'progress-bar-' + wearCls, wear + '%'));
};

var formatSmartAvailableSpare = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var spareText = col.text();
    if (spareText === '' || spareText == null) {
        col.text('');
        return;
    }
    var spare = parseFloat(spareText);
    if (isNaN(spare)) {
        col.text('');
        return;
    }
    spare = Math.max(0, Math.min(100, spare));
    var spareThreshText = smartListingCellText(row, 'smart_stats.available_spare_threshold');
    var spareThresh = (spareThreshText !== '') ? parseFloat(spareThreshText) : null;
    var spareCls = 'success';
    if ((spareThresh !== null && !isNaN(spareThresh) && spare < spareThresh)
        || ((spareThresh === null || isNaN(spareThresh)) && spare < 90)) {
        spareCls = 'danger';
    } else if (spare < 100) {
        spareCls = 'warning';
    }
    col.html(tipProgressBarHtml(spare, 'progress-bar-' + spareCls, spare + '%'));
};

var smartSeverityPill = function(cls, text) {
    return '<span class="label label-' + cls + '">'
        + $('<div>').text(String(text)).html() + '</span>';
};

// Match tab: historical = older than newest SMART timestamp for that serial (±5s).
// Applied after each draw so we can see all rows on the page for that serial.
var smartApplyHistoricalFlags = function(table) {
    var $rows = $(table).find('tbody tr');
    var maxBySerial = {};
    $rows.each(function() {
        var serial = $(this).attr('data-smart-serial') || '';
        var ts = parseInt($(this).attr('data-smart-ts'), 10);
        if (!serial || isNaN(ts) || ts <= 0) {
            return;
        }
        if (!maxBySerial[serial] || ts > maxBySerial[serial]) {
            maxBySerial[serial] = ts;
        }
    });
    $rows.each(function() {
        var $tr = $(this);
        var serial = $tr.attr('data-smart-serial') || '';
        var ts = parseInt($tr.attr('data-smart-ts'), 10);
        var maxTs = maxBySerial[serial] || 0;
        var historical = serial && maxTs > 0 && !isNaN(ts) && ts > 0 && (maxTs - ts) > 5;
        $tr.css('opacity', historical ? '0.72' : '');
        var $health = $tr.find('td[data-smart-health="1"]');
        $health.find('.label-default').filter(function() {
            return $(this).text() === i18n.t('smart_stats.historical');
        }).remove();
        if (historical && $health.length) {
            $health.append(
                ' <span class="label label-default">' + i18n.t('smart_stats.historical') + '</span>'
            );
        }
    });
};

$(document).on('draw.dt', function(e, settings) {
    if (!settings || !settings.nTable) {
        return;
    }
    var $table = $(settings.nTable);
    if (!$table.find('th[data-colname="smart_stats.timestamp"]').length) {
        return;
    }
    // Reset col map (hidden/visible columns can shift across listings)
    smartListingColMap = null;
    smartApplyHistoricalFlags(settings.nTable);
});

var formatSmartTemperature = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var tempText = col.text();
    if (tempText === '' || tempText == null) {
        col.text('');
        return;
    }
    var temp = parseFloat(tempText);
    if (isNaN(temp)) {
        col.text('');
        return;
    }
    var label = temp.toFixed(0) + '°C';
    // Listing: pill only when warm/hot; cool stays plain (avoid green wall)
    if (temp >= 60) {
        col.html(smartSeverityPill('danger', label));
    } else if (temp >= 50) {
        col.html(smartSeverityPill('warning', label));
    } else {
        col.text(label);
    }
};

var formatSmartUdmaCrc = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var status = col.text();
    if (status === '' || status == null) {
        col.text('');
        return;
    }
    var n = parseInt(status, 10);
    if (isNaN(n)) {
        col.text('');
        return;
    }
    // Listing: amber when >0; blank when clean
    if (n > 0) {
        col.html(smartSeverityPill('warning', n));
    } else {
        col.text('');
    }
};

var formatSmartPowerOnHours = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var status = col.text();
    if (status === '' || status == null) {
        col.text('');
        return;
    }
    var hours = parseFloat(status);
    if (isNaN(hours)) {
        col.text('');
        return;
    }
    var days = hours / 24;
    var age;
    if (days > 365) {
        age = (days / 365).toFixed(2) + ' ' + i18n.t('date.year')
            + ' (' + Math.round(days) + ' ' + i18n.t('date.day_plural') + ')';
    } else {
        age = Math.round(days) + ' ' + i18n.t('date.day_plural');
    }
    col.html('<span title="' + $('<div>').text(age).html() + '">' + $('<div>').text(status).html() + '</span>');
};

var formatSmartErrorCount = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var status = col.text();
    var media = smartListingCellText(row, 'smart_stats.media_data_integrity_errors');
    var err = parseInt(status, 10);
    var mediaErr = parseInt(media, 10);
    if ((!isNaN(err) && err > 0) || (!isNaN(mediaErr) && mediaErr > 0)) {
        var shown = (!isNaN(err) && err > 0) ? err : mediaErr;
        col.html(smartSeverityPill('danger', shown));
    } else {
        // Blank when clean — avoid green wall on fleet listing
        col.text('');
    }
};

var formatSmartErrorPoh = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var status = col.text();
    if (status === '' || status == null || status == '0') {
        col.text('');
        return;
    }
    var formatHoursAsAge = function(hours) {
        var days = hours / 24;
        if (days > 365) {
            return (days / 365).toFixed(2) + ' ' + i18n.t('date.year')
                + ' (' + Math.round(days) + ' ' + i18n.t('date.day_plural') + ')';
        }
        return Math.round(days) + ' ' + i18n.t('date.day_plural');
    };
    var errorOnAge = formatHoursAsAge(status);
    var sinceTitle = errorOnAge;
    // Match badge/tab: recent ≤720h = danger; older / unknown age = warning
    var cls = 'warning';
    var pohText = smartListingCellText(row, 'smart_stats.power_on_hours');
    if (pohText !== '') {
        var sinceHours = parseInt(pohText, 10) - parseInt(status, 10);
        if (!isNaN(sinceHours) && sinceHours >= 0) {
            sinceTitle = formatHoursAsAge(sinceHours)
                + ' ' + i18n.t('smart_stats.since_last_error')
                + ' · @ ' + errorOnAge;
            if (sinceHours <= 720) {
                cls = 'danger';
            }
        }
    }
    col.html(
        '<span title="' + $('<div>').text(sinceTitle).html() + '">'
        + smartSeverityPill(cls, status) + '</span>'
    );
};

// Show reallocated, or fall back to hidden current_pending_sector (widget drill-down)
var formatSmartReallocated = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var realloc = parseInt(col.text(), 10);
    var pending = parseInt(smartListingCellText(row, 'smart_stats.current_pending_sector'), 10);
    if ((!isNaN(realloc) && realloc > 0) || (!isNaN(pending) && pending > 0)) {
        var shown = (!isNaN(realloc) && realloc > 0) ? realloc : pending;
        col.html(smartSeverityPill('danger', shown));
    } else {
        col.text('');
    }
};

var formatSmartCriticalWarning = function(colNumber, row) {
    var col = $('td:eq(' + colNumber + ')', row);
    var status = String(col.text() || '').trim();
    var lower = status.toLowerCase();
    if (status === '' || lower === '0x00' || status === '0') {
        // Blank when OK — avoid green wall on fleet listing
        col.text('');
    } else {
        col.html(smartSeverityPill('danger', status));
    }
};

/* ---- Widget filters ---- */

var smartOverallHealthFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'failed' || v === 'FAILED!') {
        d.columns[colNumber].search.value = 'FAILED!';
        d.search.value = '';
    } else if (v === 'unknown' || v === 'UNKNOWN!') {
        d.columns[colNumber].search.value = 'UNKNOWN!';
        d.search.value = '';
    } else if (v === 'passed' || v === 'PASSED') {
        d.columns[colNumber].search.value = 'PASSED';
        d.search.value = '';
    }
};

var smartWearUsedFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'wear_high') {
        d.columns[colNumber].search.value = '>= 90';
        d.search.value = '';
    } else if (v === 'wear_warning') {
        d.columns[colNumber].search.value = 'BETWEEN 50 AND 89';
        d.search.value = '';
    } else if (v === 'wear_info') {
        d.columns[colNumber].search.value = 'BETWEEN 20 AND 49';
        d.search.value = '';
    } else if (v === 'wear_ok') {
        d.columns[colNumber].search.value = '< 20';
        d.search.value = '';
    } else if (v === 'wear_unknown') {
        d.columns[colNumber].search.value = 'IS NULL';
        d.search.value = '';
    }
};

var smartAvailableSpareFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'spare_critical') {
        d.columns[colNumber].search.value = '< 90';
        d.search.value = '';
    } else if (v === 'spare_warning') {
        d.columns[colNumber].search.value = 'BETWEEN 90 AND 99';
        d.search.value = '';
    } else if (v === 'spare_ok') {
        d.columns[colNumber].search.value = '>= 100';
        d.search.value = '';
    }
};

var smartTemperatureFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'temp_hot') {
        d.columns[colNumber].search.value = '>= 60';
        d.search.value = '';
    } else if (v === 'temp_warm') {
        d.columns[colNumber].search.value = 'BETWEEN 50 AND 59';
        d.search.value = '';
    } else if (v === 'temp_ok') {
        d.columns[colNumber].search.value = '< 50';
        d.search.value = '';
    } else if (v === 'temp_unknown') {
        d.columns[colNumber].search.value = 'IS NULL';
        d.search.value = '';
    }
};

var smartPowerOnAgeFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'age_over_5y') {
        d.columns[colNumber].search.value = '> 43800 AND smart_stats.power_on_hours <= 100000';
        d.search.value = '';
    } else if (v === 'age_3_to_5y') {
        d.columns[colNumber].search.value = 'BETWEEN 26281 AND 43800';
        d.search.value = '';
    } else if (v === 'age_1_to_3y') {
        d.columns[colNumber].search.value = 'BETWEEN 8761 AND 26280';
        d.search.value = '';
    } else if (v === 'age_under_1y') {
        d.columns[colNumber].search.value = 'BETWEEN 0 AND 8760';
        d.search.value = '';
    } else if (v === 'age_unknown') {
        d.columns[colNumber].search.value = 'IS NULL';
        d.search.value = '';
    }
};

var smartErrorsFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'smart_errors') {
        d.columns[colNumber].search.value = '> 0';
        smartSetColByName(d, 'smart_stats.media_data_integrity_errors', '> 0');
        d.search.value = '';
    } else if (v === 'smart_errors_none') {
        d.columns[colNumber].search.value = '= 0 AND smart_stats.media_data_integrity_errors IS NULL OR = 0';
        smartSetColByName(d, 'smart_stats.media_data_integrity_errors', '= 0 AND smart_stats.error_count IS NULL');
        d.search.value = '';
    } else if (v === 'smart_errors_unknown') {
        d.columns[colNumber].search.value = 'IS NULL AND smart_stats.media_data_integrity_errors IS NULL';
        d.search.value = '';
    }
};

var smartRecentErrorsFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'smart_error_recent' || v === 'smart_error_older') {
        d.columns[colNumber].search.value = '> 0 AND smart_stats.power_on_hours IS NOT NULL';
        d.search.value = '';
    } else if (v === 'smart_error_poh_none') {
        d.columns[colNumber].search.value = 'IS NULL OR = 0';
        d.search.value = '';
    } else if (v === 'smart_error_poh_unknown') {
        d.columns[colNumber].search.value = '> 0 AND smart_stats.power_on_hours IS NULL';
        d.search.value = '';
    }
};

var smartReallocatedFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'realloc_issues') {
        d.columns[colNumber].search.value = '> 0';
        smartSetColByName(d, 'smart_stats.current_pending_sector', '> 0');
        d.search.value = '';
    } else if (v === 'realloc_clean') {
        d.columns[colNumber].search.value = '= 0 AND smart_stats.current_pending_sector = 0';
        d.search.value = '';
    } else if (v === 'realloc_unknown') {
        d.columns[colNumber].search.value = 'IS NULL AND smart_stats.current_pending_sector = 0';
        smartSetColByName(d, 'smart_stats.current_pending_sector', 'IS NULL AND smart_stats.reallocated_sector_ct = 0');
        d.search.value = '';
    }
};

var smartNvmeCriticalFilter = function(colNumber, d) {
    var v = String(d.search.value || '');
    if (v === 'nvme_warning') {
        d.columns[colNumber].search.value = '!= 0x00';
        d.search.value = '';
    } else if (v === 'nvme_ok') {
        d.columns[colNumber].search.value = '0x00';
        d.search.value = '';
    } else if (v === 'nvme_unknown') {
        d.columns[colNumber].search.value = 'IS NULL';
        d.search.value = '';
    }
};
