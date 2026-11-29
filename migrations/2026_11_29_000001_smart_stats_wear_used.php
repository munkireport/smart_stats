<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Add wear_used, backfill from trusted sources, clamp invalid wear RAW leftovers,
 * and normalize absurd power-on hour outliers.
 * wear_leveling_count is intentionally excluded from backfill (VALUE remaining vs legacy RAW collision).
 */
class SmartStatsWearUsed extends Migration
{
    private $tableName = 'smart_stats';

    public function up()
    {
        $capsule = new Capsule();

        if (! $capsule::schema()->hasColumn($this->tableName, 'wear_used')) {
            $capsule::schema()->table($this->tableName, function (Blueprint $table) {
                $table->integer('wear_used')->nullable();
                $table->index('wear_used', 'smart_stats_wear_used_index');
            });
        }

        Capsule::connection()->statement(
            "UPDATE {$this->tableName} SET wear_leveling_count = NULL
             WHERE wear_leveling_count IS NOT NULL
               AND (wear_leveling_count < 0 OR wear_leveling_count > 100)"
        );
        Capsule::connection()->statement(
            "UPDATE {$this->tableName} SET ssd_life_left = NULL
             WHERE ssd_life_left IS NOT NULL
               AND (ssd_life_left < 0 OR ssd_life_left > 100)"
        );
        Capsule::connection()->statement(
            "UPDATE {$this->tableName} SET media_wearout_indicator = NULL
             WHERE media_wearout_indicator IS NOT NULL
               AND (media_wearout_indicator < 0 OR media_wearout_indicator > 100)"
        );

        // Portable CASE clamps (SQLite has no LEAST/GREATEST); same COALESCE order as model/widget
        Capsule::connection()->statement(
            "UPDATE {$this->tableName} SET wear_used = COALESCE(
                CASE
                    WHEN percentage_used IS NULL THEN NULL
                    WHEN percentage_used > 100 THEN 100
                    WHEN percentage_used < 0 THEN 0
                    ELSE percentage_used
                END,
                CASE
                    WHEN perc_rated_life_used IS NULL THEN NULL
                    WHEN perc_rated_life_used > 100 THEN 100
                    WHEN perc_rated_life_used < 0 THEN 0
                    ELSE perc_rated_life_used
                END,
                CASE
                    WHEN percent_lifetime_used IS NULL THEN NULL
                    WHEN percent_lifetime_used > 100 THEN 100
                    WHEN percent_lifetime_used < 0 THEN 0
                    ELSE percent_lifetime_used
                END,
                CASE
                    WHEN ssd_life_left IS NOT NULL AND ssd_life_left >= 0 AND ssd_life_left <= 100
                    THEN (100 - ssd_life_left)
                END,
                CASE
                    WHEN media_wearout_indicator IS NOT NULL
                        AND media_wearout_indicator >= 0
                        AND media_wearout_indicator <= 100
                    THEN (100 - media_wearout_indicator)
                END
            )"
        );

        // Normalize absurd power-on RAW outliers already stored
        Capsule::connection()->update(
            "UPDATE {$this->tableName} SET power_on_hours = NULL WHERE power_on_hours > 100000"
        );
    }

    public function down()
    {
        $capsule = new Capsule();
        if ($capsule::schema()->hasColumn($this->tableName, 'wear_used')) {
            $capsule::schema()->table($this->tableName, function (Blueprint $table) {
                $table->dropIndex('smart_stats_wear_used_index');
                $table->dropColumn('wear_used');
            });
        }
    }
}
