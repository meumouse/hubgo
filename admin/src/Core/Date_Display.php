<?php

namespace MeuMouse\Hubgo\Core;

use DateTimeImmutable;
use DateTimeZone;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Stored dates, formatted for the screen.
 *
 * HubGo stores a shipping date and a delivery promise as a calendar day
 * (`Y-m-d`): the day the carrier named, not an instant. Rendering one used to
 * go through `strtotime()` and `wp_date()`, which read that day as midnight UTC
 * and then moved the instant into the site's timezone — so on every store
 * behind Greenwich, Brazil included, a parcel shipped on the 8th was shown as
 * shipped on the 7th. A calendar day carries no timezone, so it is read and
 * written back in the same one.
 *
 * Three surfaces had their own copy of those five lines and therefore of the
 * bug: the tracking manager, the delivery promise and the Joinotify
 * placeholders. They all come here now.
 *
 * @since 3.3.0
 * @package MeuMouse\Hubgo\Core
 * @author MeuMouse.com
 */
class Date_Display {

    /**
     * A plain calendar day, the shape every date HubGo stores is written in.
     *
     * @since 3.3.0
     * @var string
     */
    const DAY_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';


    /**
     * Format a stored date for display.
     *
     * @since 3.3.0
     * @param mixed  $date Stored date, normally `Y-m-d`.
     * @param string $format Date format; the site's setting when empty.
     * @return string The formatted date, the value itself when it is not a date at all, '' when empty.
     */
    public static function day( $date, $format = '' ) {
        $date = is_scalar( $date ) ? (string) $date : '';

        if ( '' === $date ) {
            return '';
        }

        $format = '' !== (string) $format ? (string) $format : (string) get_option( 'date_format' );

        if ( preg_match( self::DAY_PATTERN, $date ) ) {
            $utc = new DateTimeZone( 'UTC' );
            $day = DateTimeImmutable::createFromFormat( 'Y-m-d|', $date, $utc );

            return $day ? wp_date( $format, $day->getTimestamp(), $utc ) : $date;
        }

        // Not a plain day: a legacy value or something an import wrote, which
        // may carry a time of its own. That is an instant, and an instant does
        // belong in the store's timezone.
        $timestamp = strtotime( $date );

        return $timestamp ? wp_date( $format, $timestamp ) : $date;
    }
}
