<div id="smart_stats"></div>

<h2>
    <i class="fa fa-stethoscope"></i>
    <span data-i18n="smart_stats.clienttabtitle"></span>
    <span id="smart_stats-overall"></span>
</h2>

<script>
$(document).on('appReady', function(){
    $.getJSON(appUrl + '/module/smart_stats/get_client_tab_data/' + serialNumber, function(data){
        // Skip identity + raw wear sources once wear_used bar is shown
        var skipThese = ['id','serial_number','disk_number','temperature_unit'];
        var wearSourceFields = ['percentage_used','perc_rated_life_used','percent_lifetime_used',
            'ssd_life_left','media_wearout_indicator','wear_leveling_count'];
        var esc = function(value) {
            return String(value == null ? '' : value)
                .replace(/&/g, '&amp;')
                .replace(/"/g, '&quot;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
        };
        var formatHoursAsAge = function(hours) {
            var days = hours / 24;
            if (days > 365) {
                return (days / 365).toFixed(2) + ' ' + i18n.t('date.year')
                    + ' (' + Math.round(days) + ' ' + i18n.t('date.day_plural') + ')';
            }
            return Math.round(days) + ' ' + i18n.t('date.day_plural');
        };
        // Derive wear % when wear_used is null (legacy rows / missing Percentage Used).
        var deriveWearUsed = function(d) {
            if (d.wear_used != null && d.wear_used !== '') {
                var w = parseFloat(d.wear_used);
                return isNaN(w) ? null : Math.max(0, Math.min(100, w));
            }
            var usedFields = ['percentage_used', 'perc_rated_life_used', 'percent_lifetime_used'];
            for (var i = 0; i < usedFields.length; i++) {
                var f = usedFields[i];
                if (d[f] != null && d[f] !== '') {
                    var u = parseInt(d[f], 10);
                    if (!isNaN(u)) {
                        return Math.max(0, Math.min(100, u));
                    }
                }
            }
            // SSD_Life_Left / Media_Wearout VALUE = life remaining. Skip wear_leveling_count:
            // DB mixes VALUE (remaining) with legacy RAW counts.
            var remFields = ['ssd_life_left', 'media_wearout_indicator'];
            for (var j = 0; j < remFields.length; j++) {
                var rf = remFields[j];
                if (d[rf] != null && d[rf] !== '') {
                    var rem = parseInt(d[rf], 10);
                    if (!isNaN(rem) && rem >= 0 && rem <= 100) {
                        return 100 - rem;
                    }
                }
            }
            return null;
        };
        var isStubDrive = function(d) {
            var modelHint = d.device_model || d.model_number || '';
            return modelHint === '[No Information Found]';
        };
function tipProgressBarHtml(widthPercent, barClass, label) {
            return '<div class="progress">' + '<div class="progress-bar ' + barClass + '" role="progressbar" style="width: ' + widthPercent + '%;">' + label + '</div>' + '</div>';
        }
        var wearBarHtml = function(wear) {
            var wearCls = wear >= 90 ? 'danger'
                : (wear >= 50 ? 'warning' : (wear >= 20 ? 'info' : 'success'));
            return tipProgressBarHtml(wear, 'progress-bar-'+wearCls, wear+'%');
        };

        var $badge = $('#smart_stats-cnt');
        var $overall = $('#smart_stats-overall');
        $badge.text('').removeClass('alert-danger alert-warning alert-info alert-success');
        $overall.empty();

        if (!data || !data.length) {
            // No drives — claim blank so prefetch cannot stick a stale !.
            $badge.empty().hide()
                .removeClass('alert-success alert-warning alert-danger alert-info');
            return;
        }

        // Latest check-in timestamp = current drives; older rows are historical leftovers.
        // Tolerate a few seconds of skew for multi-disk check-ins written across a second boundary.
        var maxTs = 0;
        $.each(data, function(i, d) {
            if (isStubDrive(d)) {
                return;
            }
            var ts = parseInt(d.timestamp, 10);
            if (!isNaN(ts) && ts > maxTs) {
                maxTs = ts;
            }
        });
        var isCurrentDrive = function(d) {
            if (maxTs <= 0 || isStubDrive(d)) {
                return false;
            }
            var ts = parseInt(d.timestamp, 10);
            return !isNaN(ts) && (maxTs - ts) <= 5;
        };

        // Only stubs / no usable timestamps — blank badge (do not claim Passed).
        if (maxTs <= 0) {
            $badge.empty().hide()
                .removeClass('alert-success alert-warning alert-danger alert-info');
            return;
        }

        // Grade worst issue across *current* drives only (not historical / stubs).
        // 0 = ok, 1 = warning, 2 = danger
        var worstLevel = 0;
        var failedHealth = false;
        var unknownHealth = false;

        $.each(data, function(i, d) {
            if (!isCurrentDrive(d)) {
                return;
            }
            var health = d.overall_health || '';
            if (health === 'FAILED!') {
                worstLevel = 2;
                failedHealth = true;
            } else if (health === 'UNKNOWN!' && worstLevel < 1) {
                worstLevel = 1;
                unknownHealth = true;
            }

            var errorCount = (d.error_count != null && d.error_count !== '') ? parseInt(d.error_count, 10) : 0;
            var mediaErr = (d.media_data_integrity_errors != null && d.media_data_integrity_errors !== '')
                ? parseInt(d.media_data_integrity_errors, 10) : 0;
            if (mediaErr > 0) {
                worstLevel = 2;
            }

            var errorPoh = (d.error_poh != null && d.error_poh !== '') ? parseInt(d.error_poh, 10) : 0;
            var poh = (d.power_on_hours != null && d.power_on_hours !== '') ? parseInt(d.power_on_hours, 10) : null;
            if (errorCount > 0 || errorPoh > 0) {
                if (errorPoh > 0 && poh !== null && !isNaN(poh) && (poh - errorPoh) <= 720) {
                    worstLevel = 2;
                } else if (worstLevel < 1) {
                    worstLevel = 1;
                }
            }

            var realloc = (d.reallocated_sector_ct != null && d.reallocated_sector_ct !== '')
                ? parseInt(d.reallocated_sector_ct, 10) : 0;
            var pending = (d.current_pending_sector != null && d.current_pending_sector !== '')
                ? parseInt(d.current_pending_sector, 10) : 0;
            if (realloc > 0 || pending > 0) {
                worstLevel = 2;
            }

            var offlineUnc = (d.offline_uncorrectable != null && d.offline_uncorrectable !== '')
                ? parseInt(d.offline_uncorrectable, 10) : 0;
            var reportedUnc = (d.reported_uncorrect != null && d.reported_uncorrect !== '')
                ? parseInt(d.reported_uncorrect, 10) : 0;
            var endToEnd = (d.endtoend_error != null && d.endtoend_error !== '')
                ? parseInt(d.endtoend_error, 10) : 0;
            if (offlineUnc > 0 || reportedUnc > 0 || endToEnd > 0) {
                worstLevel = 2;
            }

            var crit = (d.critical_warning != null) ? String(d.critical_warning).trim() : '';
            if (crit !== '' && crit.toLowerCase() !== '0x00' && crit !== '0') {
                worstLevel = 2;
            }

            if (d.available_spare != null && d.available_spare !== '') {
                var spare = parseFloat(d.available_spare);
                var threshold = (d.available_spare_threshold != null && d.available_spare_threshold !== '')
                    ? parseFloat(d.available_spare_threshold) : null;
                if (threshold !== null && !isNaN(threshold) && spare < threshold) {
                    worstLevel = 2;
                } else if ((threshold === null || isNaN(threshold)) && spare < 90) {
                    worstLevel = 2;
                } else if (spare < 100 && worstLevel < 1) {
                    worstLevel = 1;
                }
            }

            var wearGrade = deriveWearUsed(d);
            if (wearGrade != null && wearGrade >= 90) {
                worstLevel = 2;
            } else if (wearGrade != null && wearGrade >= 50 && worstLevel < 1) {
                worstLevel = 1;
            }

            if (d.temperature_celsius != null && d.temperature_celsius !== '') {
                var temp = parseFloat(d.temperature_celsius);
                if (!isNaN(temp) && temp >= 60 && worstLevel < 1) {
                    worstLevel = 1;
                }
            }

            // UDMA/CRC = cable/link noise (amber), not media failure
            var udma = (d.udma_crc_error_count != null && d.udma_crc_error_count !== '')
                ? parseInt(d.udma_crc_error_count, 10) : 0;
            var crc = (d.crc_error_count != null && d.crc_error_count !== '')
                ? parseInt(d.crc_error_count, 10) : 0;
            if ((udma > 0 || crc > 0) && worstLevel < 1) {
                worstLevel = 1;
            }
        });

        // Pill stuck after the title/name with a small gap (leading space is lost by $()).
        var makeHealthPill = function(text, labelClass) {
            return $('<span>')
                .addClass('label ' + labelClass)
                .css('margin-left', '8px')
                .text(text);
        };
        // Bootstrap label pills (same as overall health) for severity scalars
        var severityPill = function(cls, text) {
            return '<span class="label label-'+cls+'">'+text+'</span>';
        };
        var zeroGoodClass = function(val) {
            var n = parseInt(val, 10);
            if (isNaN(n)) { return ''; }
            return n > 0 ? 'danger' : 'success';
        };
        var linkNoiseClass = function(val) {
            var n = parseInt(val, 10);
            if (isNaN(n)) { return ''; }
            return n > 0 ? 'warning' : 'success';
        };

        // Overall title indicator + Show-menu badge
        if (worstLevel >= 2) {
            var dangerText = failedHealth ? i18n.t('failing') : '!';
            $overall.empty().append(makeHealthPill(dangerText, 'label-danger'));
            $badge.removeClass('alert-success alert-warning alert-danger alert-info')
                .addClass('alert-danger')
                .text(dangerText)
                .css('display', '');
        } else if (worstLevel >= 1) {
            var warnText = unknownHealth ? i18n.t('unknown') : '!';
            $overall.empty().append(makeHealthPill(warnText, 'label-warning'));
            $badge.removeClass('alert-success alert-warning alert-danger alert-info')
                .addClass('alert-warning')
                .text(warnText)
                .css('display', '');
        } else {
            $overall.empty().append(makeHealthPill(i18n.t('smart_stats.passed'), 'label-success'));
            // Keep Show-menu badge blank when healthy (matches tab_badges).
            $badge.empty().hide()
                .removeClass('alert-success alert-warning alert-danger alert-info');
        }

        // Current drives first, then historical (already sorted by timestamp DESC from API)
        data.sort(function(a, b) {
            var ac = isCurrentDrive(a) ? 0 : 1;
            var bc = isCurrentDrive(b) ? 0 : 1;
            if (ac !== bc) { return ac - bc; }
            return (parseInt(b.timestamp, 10) || 0) - (parseInt(a.timestamp, 10) || 0);
        });

        $.each(data, function(i,d){
            var historical = !isCurrentDrive(d);
            var wearVal = deriveWearUsed(d);
            var skipForDrive = skipThese.slice();
            if (wearVal != null) {
                skipForDrive = skipForDrive.concat(wearSourceFields);
            }

            // Generate rows from data
            var rows = ''
            var drive_health = ""
            if (wearVal != null) {
                rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.wear_used'))+'</th><td>'
                    + wearBarHtml(wearVal) + '</td></tr>';
            }
            for (var prop in d){
                // Skip skipThese
                if(skipForDrive.indexOf(prop) == -1){
                    if (prop == "wear_used") {
                        // Already rendered from deriveWearUsed()
                        continue;
                    }
                    if (prop == "available_spare" && d[prop] != null && d[prop] !== ''){
                        var sparePct = parseFloat(d[prop]);
                        if (!isNaN(sparePct)) {
                            sparePct = Math.max(0, Math.min(100, sparePct));
                            var spareThresh = (d.available_spare_threshold != null && d.available_spare_threshold !== '')
                                ? parseFloat(d.available_spare_threshold) : null;
                            var spareCls = 'success';
                            if ((spareThresh !== null && !isNaN(spareThresh) && sparePct < spareThresh)
                                || ((spareThresh === null || isNaN(spareThresh)) && sparePct < 90)) {
                                spareCls = 'danger';
                            } else if (sparePct < 100) {
                                spareCls = 'warning';
                            }
                            rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.available_spare'))+'</th><td>'
                                + tipProgressBarHtml(sparePct, 'progress-bar-'+spareCls, sparePct+'%')
                                + '</td></tr>';
                        }
                    } else if (d[prop] == null){
                       // Do nothing for the nulls to blank them
                    } else if (d[prop] == "" && d[prop] != "0"){
                       // Do nothing for the nulls to blank them

                    } else if (d[prop] == "Enabled"){ // Localize enabled
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'+esc(i18n.t('yes'))+'</td></tr>';
                    } else if (d[prop] == "Disabled"){ // Localize disabled
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'+esc(i18n.t('no'))+'</td></tr>';

                    } else if (d[prop] == "In smartctl database [for details use: -P show]" || d[prop] == "In smartctl database"){ // Localize if drive is in database
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'+esc(i18n.t('yes'))+'</td></tr>';
                    } else if (d[prop] == "Not in smartctl database [for details use: -P showall]" || d[prop] == "Not smartctl database"){ // Localize if drive is not in database
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'+esc(i18n.t('no'))+'</td></tr>';

                    } else if (prop == "error_poh" && d[prop] != 0 && d[prop] != null && d[prop] !== ''){ // Format SMART Error Power on Hours + recency
                       var errorOnAge = formatHoursAsAge(d[prop]);
                       var sinceTitle = errorOnAge;
                       // Match badge: recent ≤720h = danger; older / unknown age = warning
                       var errorPohCls = 'warning';
                       if (d.power_on_hours != null && d.power_on_hours !== '' && d.power_on_hours !== 0) {
                           var sinceHours = parseInt(d.power_on_hours, 10) - parseInt(d[prop], 10);
                           if (!isNaN(sinceHours) && sinceHours >= 0) {
                               sinceTitle = formatHoursAsAge(sinceHours)
                                   + ' ' + i18n.t('smart_stats.since_last_error')
                                   + ' · @ ' + errorOnAge;
                               if (sinceHours <= 720) {
                                   errorPohCls = 'danger';
                               }
                           }
                       }
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td title="'+esc(sinceTitle)+'">'
                           + severityPill(errorPohCls, esc(d[prop])) + '</td></tr>';
                    } else if (prop == "power_on_hours" || prop == "power_on_hours_nvme"){ // Format Power on Hours
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td><span title="'+esc(formatHoursAsAge(d[prop]))+'">'+esc(d[prop])+'</span></td></tr>';

                    } else if (prop == "error_count"){ // Format SMART Error count
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'
                           + severityPill(zeroGoodClass(d[prop]), esc(d[prop])) + '</td></tr>';

                    } else if (prop == "media_data_integrity_errors"
                            || prop == "reallocated_sector_ct"
                            || prop == "current_pending_sector"
                            || prop == "offline_uncorrectable"
                            || prop == "reported_uncorrect"
                            || prop == "endtoend_error") {
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'
                           + severityPill(zeroGoodClass(d[prop]), esc(d[prop])) + '</td></tr>';

                    } else if (prop == "udma_crc_error_count" || prop == "crc_error_count") {
                       // Cable/link CRC — amber when >0, green when clean
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'
                           + severityPill(linkNoiseClass(d[prop]), esc(d[prop])) + '</td></tr>';

                    } else if (prop == "critical_warning") {
                       var critRaw = String(d[prop]).trim();
                       var critOk = (critRaw === '' || critRaw.toLowerCase() === '0x00' || critRaw === '0');
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'
                           + severityPill(critOk ? 'success' : 'danger', esc(d[prop])) + '</td></tr>';

                    } else if (prop == "total_lbas_written" || prop == "total_lbas_read"){ // Format LBAs Read/Written
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'+esc(d[prop])+' ('+esc(fileSize(d[prop] * 512))+')</td></tr>';

                    } else if (prop == "timestamp"){ // Format timestamp
                       var timestamp = (d[prop] * 1000)
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'+esc(moment(+timestamp).format("YYYY-MM-DD H:mm:ss"))+'</td></tr>';

                    } else if (prop == "airflow_temperature_cel" || prop == "temperature_celsius" || prop == "temperature_nvme"){ // Format temperatures
                       temperature_c = parseFloat(d[prop]).toFixed(1);
                       temperature_f = ((d[prop] * 9/5 ) + 32 ).toFixed(1);
                       var tempNum = parseFloat(d[prop]);
                       var tempCls = 'success';
                       if (!isNaN(tempNum)) {
                           if (tempNum >= 60) { tempCls = 'danger'; }
                           else if (tempNum >= 50) { tempCls = 'warning'; }
                       }
                       var tempLabel = (d['temperature_unit'] == "F")
                            ? (temperature_f + '°F')
                            : (temperature_c + '°C');
                       var tempTitle = (d['temperature_unit'] == "F")
                            ? (temperature_c + '°C')
                            : (temperature_f + '°F');
                       rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td title="'+esc(tempTitle)+'">'
                           + severityPill(tempCls, esc(tempLabel)) + '</td></tr>';

                    } else if (prop == "overall_health"){
                        if (d['overall_health'] == "PASSED"){
                           drive_health = makeHealthPill(i18n.t('smart_stats.passed'), 'label-success');
                        } else if (d['overall_health'] == "UNKNOWN!"){
                            drive_health = makeHealthPill(i18n.t('unknown'), 'label-warning');
                        } else if (d['overall_health'] == "FAILED!"){
                           drive_health = makeHealthPill(i18n.t('failing'), 'label-danger');
                        } else {
                           drive_health = makeHealthPill(d['overall_health'], 'label-danger');
                        }

                    } else if (prop == "wear_leveling_count") {
                        // Hide absurd RAW leftovers (>100); VALUE is 0–100
                        var wlc = parseInt(d[prop], 10);
                        if (!isNaN(wlc) && wlc >= 0 && wlc <= 100) {
                            rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'+esc(d[prop])+'</td></tr>';
                        }
                    } else {
                        rows = rows + '<tr><th>'+esc(i18n.t('smart_stats.'+prop))+'</th><td>'+esc(d[prop])+'</td></tr>';
                    }
                }
            }
            if (isStubDrive(d)) {
                // Skip empty smartctl stubs
                return;
            }

            var $heading = $('<h4>')
                .append($('<i>').addClass('fa fa-stethoscope'))
                .append(document.createTextNode(' /dev/disk' + d.disk_number));
            if (drive_health) {
                $heading.append(drive_health);
            }
            if (historical) {
                $heading.append(makeHealthPill(i18n.t('smart_stats.historical'), 'label-default'));
            }
            var $wrap = $('<div style="max-width:650px;">')
                .addClass('table-responsive');
            if (historical) {
                $wrap.css('opacity', '0.72');
            }
            $('#smart_stats-tab')
                .append($heading)
                .append($wrap
                    .append($('<table>')
                        .addClass('table table-striped table-condensed')
                        .append($('<tbody>')
                            .append(rows))))
        })
    }).fail(function() {
        // Fail ≠ healthy: show ? so transient errors don't wipe a good prefetch.
        $('#smart_stats-cnt')
            .text('?')
            .removeClass('alert-success alert-warning alert-danger alert-info')
            .addClass('alert-warning')
            
            .css('display', '');
    });
});
</script>
