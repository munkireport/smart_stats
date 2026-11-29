<?php 

/**
 * Smart_stats_controller class
 *
 * @package smart_stats
 * @author tuxudo
 **/
class Smart_stats_controller extends Module_controller
{
    function __construct()
    {
        $this->module_path = dirname(__FILE__);
    }

    /**
    * Default method
    *
    * @author AvB
    **/
    function index()
    {
        echo "You've loaded the smart_stats module!";
    }
    
    /**
    * Get data for SSD Service Program widget
    * https://www.apple.com/support/13-inch-macbook-pro-solid-state-drive-service-program/
    * Research done by @eholtam/@poundbangbash
    *
    * @return void
    * @author tuxudo
    **/
    public function ssd_service_check()
    {
        $sql = "SELECT COUNT(
                            CASE WHEN `firmware_version` = 'CXS4JA0Q' AND (SUBSTRING(`serial_number`, 4, 1) = 'V' 
                            OR SUBSTRING(`serial_number`, 4, 1) = 'W') 
                            THEN 1 END) AS 'unfixed',
                        COUNT(
                            CASE WHEN `firmware_version` = 'CXS4LA0Q' AND (SUBSTRING(`serial_number`, 4, 1) = 'V'
                            OR SUBSTRING(`serial_number`, 4, 1) = 'W')
                            THEN 1 END) AS 'fixed',
                        COUNT(
                            CASE WHEN (`firmware_version` = 'CXS4JA0Q' OR `firmware_version` = 'CXS4LA0Q') AND SUBSTRING(`serial_number`, 4, 1) <> 'V'
                            AND SUBSTRING(`serial_number`, 4, 1) <> 'W'
                            THEN 1 END) AS 'not_affected'
                        
                        FROM smart_stats
                        LEFT JOIN reportdata USING (serial_number)
                        WHERE `model_number` = 'APPLE SSD SM0256L'
                        ".get_machine_group_filter('AND');

        $out = [];
        $queryobj = new Smart_stats_model();
        foreach($queryobj->query($sql)[0] as $label => $value){
                $out[] = ['label' => $label, 'count' => $value];
        }

        jsonView($out);
    }
    
     /**
     * Get SMART pass/fail/unknown for widget
     *
     * @return void
     * @author tuxudo
     **/
    public function get_smart_stats()
    {
        $sql = "SELECT COUNT(CASE WHEN overall_health='PASSED' THEN 1 END) AS passed,
                        COUNT(CASE WHEN overall_health='UNKNOWN!' THEN 1 END) AS unknown,
                        COUNT(CASE WHEN overall_health='FAILED!' THEN 1 END) AS failed
                        FROM smart_stats
                        LEFT JOIN reportdata USING(serial_number)
                        ".get_machine_group_filter();

        $this->jsonLabelCounts($sql);
    }

    /**
     * NVMe Available Spare % buckets.
     * Critical: below vendor threshold (or < 90% if no threshold).
     * Warning: below 100% but not critical. OK: 100%+.
     **/
    public function get_available_spare_stats()
    {
        $sql = "SELECT
                    COUNT(CASE WHEN (
                            available_spare_threshold IS NOT NULL
                            AND available_spare < available_spare_threshold
                        ) OR (
                            available_spare_threshold IS NULL
                            AND available_spare < 90
                        ) THEN 1 END) AS critical,
                    COUNT(CASE WHEN available_spare < 100
                        AND NOT (
                            (available_spare_threshold IS NOT NULL
                                AND available_spare < available_spare_threshold)
                            OR (available_spare_threshold IS NULL
                                AND available_spare < 90)
                        ) THEN 1 END) AS warning,
                    COUNT(CASE WHEN available_spare >= 100 THEN 1 END) AS ok
                FROM smart_stats
                LEFT JOIN reportdata USING(serial_number)
                WHERE available_spare IS NOT NULL
                ".get_machine_group_filter('AND');

        $this->jsonLabelCounts($sql);
    }

    /**
     * Derived SSD wear used % buckets (wear_used).
     * High: ≥ 90%. Warning: 50–89%. Info: 20–49%. OK: < 20%.
     **/
    public function get_wear_used_stats()
    {
        $sql = "SELECT
                    COUNT(CASE WHEN wear_used >= 90 THEN 1 END) AS high,
                    COUNT(CASE WHEN wear_used >= 50 AND wear_used < 90 THEN 1 END) AS warning,
                    COUNT(CASE WHEN wear_used >= 20 AND wear_used < 50 THEN 1 END) AS info,
                    COUNT(CASE WHEN wear_used IS NOT NULL AND wear_used < 20 THEN 1 END) AS ok,
                    COUNT(CASE WHEN wear_used IS NULL THEN 1 END) AS unknown
                FROM smart_stats
                LEFT JOIN reportdata USING(serial_number)
                ".get_machine_group_filter();

        $this->jsonLabelCounts($sql);
    }

    /**
     * Reallocated or pending sector counts for widget.
     * Scoped to disks that report either ATA attribute (NVMe usually has neither).
     * clean = both columns exactly 0 (matches listing filter).
     **/
    public function get_reallocated_stats()
    {
        $sql = "SELECT
                    COUNT(CASE WHEN COALESCE(reallocated_sector_ct, 0) > 0
                        OR COALESCE(current_pending_sector, 0) > 0 THEN 1 END) AS issues,
                    COUNT(CASE WHEN reallocated_sector_ct = 0
                        AND current_pending_sector = 0 THEN 1 END) AS clean,
                    COUNT(CASE WHEN COALESCE(reallocated_sector_ct, 0) = 0
                        AND COALESCE(current_pending_sector, 0) = 0
                        AND (reallocated_sector_ct IS NULL OR current_pending_sector IS NULL)
                        THEN 1 END) AS unknown
                FROM smart_stats
                LEFT JOIN reportdata USING(serial_number)
                WHERE (
                    reallocated_sector_ct IS NOT NULL
                    OR current_pending_sector IS NOT NULL
                )
                ".get_machine_group_filter('AND');

        $this->jsonLabelCounts($sql);
    }

    /**
     * SMART error counters for widget.
     * ATA error_count and NVMe media_data_integrity_errors only.
     * error_info_log_entries is a log counter, not a failure signal — excluded.
     **/
    public function get_error_stats()
    {
        // none / unknown match listing filters (see smart_stats_listing.yml / js/smart_stats.js).
        // none: COALESCE both to 0 and at least one column present
        // unknown: both NULL
        $sql = "SELECT
                    COUNT(CASE WHEN COALESCE(error_count, 0) > 0
                        OR COALESCE(media_data_integrity_errors, 0) > 0 THEN 1 END) AS errors,
                    COUNT(CASE WHEN COALESCE(error_count, 0) = 0
                        AND COALESCE(media_data_integrity_errors, 0) = 0
                        AND (error_count IS NOT NULL OR media_data_integrity_errors IS NOT NULL)
                        THEN 1 END) AS none,
                    COUNT(CASE WHEN error_count IS NULL
                        AND media_data_integrity_errors IS NULL THEN 1 END) AS unknown
                FROM smart_stats
                LEFT JOIN reportdata USING(serial_number)
                ".get_machine_group_filter();

        $this->jsonLabelCounts($sql);
    }

    /**
     * Recent vs older ATA SMART errors for widget.
     * Recency = power_on_hours - error_poh (drive power-on hours since last error).
     * Recent ≤ 720 hours (~30 days). Requires error_poh (ATA SMART error log).
     **/
    public function get_recent_error_stats()
    {
        $sql = "SELECT
                    COUNT(CASE WHEN error_poh IS NOT NULL AND error_poh > 0
                        AND power_on_hours IS NOT NULL
                        AND (power_on_hours - error_poh) <= 720 THEN 1 END) AS recent,
                    COUNT(CASE WHEN error_poh IS NOT NULL AND error_poh > 0
                        AND power_on_hours IS NOT NULL
                        AND (power_on_hours - error_poh) > 720 THEN 1 END) AS older,
                    COUNT(CASE WHEN error_poh IS NULL OR error_poh = 0 THEN 1 END) AS none,
                    COUNT(CASE WHEN error_poh IS NOT NULL AND error_poh > 0
                        AND power_on_hours IS NULL THEN 1 END) AS unknown
                FROM smart_stats
                LEFT JOIN reportdata USING(serial_number)
                ".get_machine_group_filter();

        $this->jsonLabelCounts($sql);
    }

    /**
     * NVMe Critical Warning field for widget (canonical 0x00 after normalize).
     **/
    public function get_nvme_critical_warning_stats()
    {
        $sql = "SELECT
                    COUNT(CASE WHEN critical_warning IS NOT NULL
                        AND critical_warning != ''
                        AND critical_warning != '0x00'
                        THEN 1 END) AS warning,
                    COUNT(CASE WHEN critical_warning = '0x00' THEN 1 END) AS ok,
                    COUNT(CASE WHEN critical_warning IS NULL OR critical_warning = ''
                        THEN 1 END) AS unknown
                FROM smart_stats
                LEFT JOIN reportdata USING(serial_number)
                ".get_machine_group_filter();

        $this->jsonLabelCounts($sql);
    }

    /**
     * Drive temperature buckets (°C) for widget.
     **/
    public function get_temperature_stats()
    {
        $temp = "CAST(NULLIF(temperature_celsius, '') AS DECIMAL(10,2))";

        $sql = "SELECT
                    COUNT(CASE WHEN temp_c >= 60 THEN 1 END) AS hot,
                    COUNT(CASE WHEN temp_c >= 50 AND temp_c < 60 THEN 1 END) AS warm,
                    COUNT(CASE WHEN temp_c IS NOT NULL AND temp_c < 50 THEN 1 END) AS ok,
                    COUNT(CASE WHEN temp_c IS NULL THEN 1 END) AS unknown
                FROM (
                    SELECT {$temp} AS temp_c
                    FROM smart_stats
                    LEFT JOIN reportdata USING(serial_number)
                    ".get_machine_group_filter()."
                ) AS temp_rows";

        $this->jsonLabelCounts($sql);
    }

    /**
     * Power-on hours age buckets for widget.
     * Absurd RAW values are nulled on ingest / migration (>100000).
     **/
    public function get_power_on_age_stats()
    {
        $sql = "SELECT
                    COUNT(CASE WHEN power_on_hours > 43800 AND power_on_hours <= 100000 THEN 1 END) AS over_5y,
                    COUNT(CASE WHEN power_on_hours > 26280 AND power_on_hours <= 43800 THEN 1 END) AS y3_to_5,
                    COUNT(CASE WHEN power_on_hours > 8760 AND power_on_hours <= 26280 THEN 1 END) AS y1_to_3,
                    COUNT(CASE WHEN power_on_hours IS NOT NULL AND power_on_hours <= 8760 THEN 1 END) AS under_1y,
                    COUNT(CASE WHEN power_on_hours IS NULL THEN 1 END) AS unknown
                FROM smart_stats
                LEFT JOIN reportdata USING(serial_number)
                ".get_machine_group_filter();

        $this->jsonLabelCounts($sql);
    }

    /**
     * Run a COUNT…AS label query and emit button-widget JSON.
     **/
    private function jsonLabelCounts($sql)
    {
        $out = [];
        $queryobj = new Smart_stats_model();
        $rows = $queryobj->query($sql);
        if (! empty($rows[0])) {
            foreach ($rows[0] as $label => $value) {
                $out[] = ['label' => $label, 'count' => $value];
            }
        }
        jsonView($out);
    }

    /**
     * Retrieve data in json format for client tab
     *
     * @return void
     * @author tuxudo
     **/
    public function get_client_tab_data($serial_number = '')
    {
        $serial_number = preg_replace("/[^A-Za-z0-9_\-]/", '', $serial_number);

        $sql = "SELECT smart_stats.*
                    FROM smart_stats
                    LEFT JOIN reportdata USING (serial_number)
                    WHERE smart_stats.serial_number = ?
                    ".get_machine_group_filter('AND')."
                    ORDER BY smart_stats.timestamp DESC, smart_stats.disk_number ASC";

        $obj = new View();
        $queryobj = new Smart_stats_model();
        $smart_stats_tab = $queryobj->query($sql, array($serial_number));

        $array_id = (count($smart_stats_tab) - 1);
        while ($array_id > -1) {
            $smart_stats_tab[$array_id]->temperature_unit = env('TEMPERATURE_UNIT', "C");
            $array_id--;
        }

        $obj->view('json', array('msg' => current(array('msg' => $smart_stats_tab))));
    }
} // END class Smart_stats_controller
