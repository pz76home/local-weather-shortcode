<?php
/**
 * Plugin Name: Local Weather Shortcode
 * Description: Displays local weather information using IP geolocation and OpenWeatherMap API in a shortcode.
 * Version: 1.1
 * Author: Your Name
 * License: GPL2
 */

// Define the option name for the API key in WordPress settings
if ( ! defined( 'LWSC_OWM_API_KEY_OPTION' ) ) {
    define( 'LWSC_OWM_API_KEY_OPTION', 'lwsc_openweathermap_api_key' );
}

/**
 * Add the plugin settings page to the WordPress admin menu.
 */
function lwsc_add_admin_menu() {
    add_options_page(
        'Local Weather Settings',      // Page title
        'Local Weather',               // Menu title
        'manage_options',              // Capability required to access
        'local-weather-shortcode',     // Menu slug
        'lwsc_settings_page_content'   // Callback function to render the page content
    );
}
add_action( 'admin_menu', 'lwsc_add_admin_menu' );

/**
 * Register the plugin settings.
 */
function lwsc_settings_init() {
    register_setting(
        'local_weather_settings_group', // Option group name
        LWSC_OWM_API_KEY_OPTION,        // Option name
        'lwsc_sanitize_api_key'         // Sanitize callback function
    );

    add_settings_section(
        'lwsc_main_settings_section',    // Section ID
        'OpenWeatherMap API Settings',   // Section title
        'lwsc_settings_section_callback',// Callback function for section content
        'local-weather-shortcode'        // Page slug where this section appears
    );

    add_settings_field(
        'lwsc_owm_api_key_field',        // Field ID
        'OpenWeatherMap API Key',        // Field title
        'lwsc_api_key_field_callback',   // Callback function to render the field
        'local-weather-shortcode',       // Page slug where this field appears
        'lwsc_main_settings_section'     // Section ID where this field belongs
    );
}
add_action( 'admin_init', 'lwsc_settings_init' );

/**
 * Callback function for the settings section description.
 */
function lwsc_settings_section_callback() {
    echo '<p>Enter your OpenWeatherMap API key below to enable weather display.</p>';
    echo '<p>You can get an API key from <a href="https://openweathermap.org/api" target="_blank">OpenWeatherMap</a>.</p>';
}

/**
 * Callback function to render the API key input field.
 */
function lwsc_api_key_field_callback() {
    $api_key = get_option( LWSC_OWM_API_KEY_OPTION );
    echo '<input type="text" id="lwsc_owm_api_key_field" name="' . esc_attr( LWSC_OWM_API_KEY_OPTION ) . '" value="' . esc_attr( $api_key ) . '" class="regular-text" placeholder="Enter your OpenWeatherMap API key here">';
}

/**
 * Sanitize the API key input.
 *
 * @param string $input The raw API key input.
 * @return string The sanitized API key.
 */
function lwsc_sanitize_api_key( $input ) {
    // Sanitize the input - remove whitespace, allow alphanumeric characters and hyphens.
    return sanitize_text_field( trim( $input ) );
}

/**
 * Renders the content of the plugin settings page.
 */
function lwsc_settings_page_content() {
    ?>
    <div class="wrap">
        <h1>Local Weather Shortcode Settings</h1>
        <form action="options.php" method="post">
            <?php
            settings_fields( 'local_weather_settings_group' ); // Output security fields and hidden settings fields
            do_settings_sections( 'local-weather-shortcode' ); // Output setting sections and their fields
            submit_button( 'Save Settings' ); // Output the save button
            ?>
        </form>
    </div>
    <?php
}

/**
 * Main function to fetch and display local weather.
 * This function will be hooked to the shortcode.
 *
 * @param array $atts Shortcode attributes.
 * @return string HTML output for the weather display.
 */
function lwsc_display_local_weather_shortcode( $atts ) {
    // Default attributes for the shortcode
    $atts = shortcode_atts( array(
        'units' => 'metric', // or 'imperial' for Fahrenheit
        'lang'  => 'en',     // Language for OpenWeatherMap response
    ), $atts, 'local_weather' );

    $output = '<div class="local-weather-display">';

    // Get the API key from WordPress settings
    $owm_api_key = get_option( LWSC_OWM_API_KEY_OPTION );

    if ( empty( $owm_api_key ) ) {
        if ( current_user_can( 'manage_options' ) ) {
            $output .= '<p style="color: red;">OpenWeatherMap API Key is not configured. Please go to <a href="' . esc_url( admin_url( 'options-general.php?page=local-weather-shortcode' ) ) . '">Local Weather Settings</a> to set it.</p>';
        } else {
            $output .= '<p>Weather service is not fully configured. Please contact the site administrator.</p>';
        }
        $output .= '</div>';
        return $output;
    }

    // 1. Get the user's IP address
    $user_ip = lwsc_get_user_ip();
    if ( ! $user_ip ) {
        $output .= '<p>Unable to determine your IP address for weather lookup.</p>';
        $output .= '</div>';
        return $output;
    }

    // 2. Get geolocation data from IP using ip-api.com
    // ip-api.com is used here as it's simple and doesn't require an API key for basic usage.
    // For production, consider a more robust, potentially paid, geolocation service or client-side geolocation.
    $geolocation_url = "http://ip-api.com/json/{$user_ip}?fields=lat,lon,city,regionName,country";
    $geo_data        = lwsc_fetch_data_from_api( $geolocation_url, 'lwsc_geo_cache_' . md5($user_ip), 3600 ); // Cache for 1 hour

    if ( ! $geo_data || ! isset( $geo_data->lat, $geo_data->lon ) || $geo_data->status === 'fail') {
        $output .= '<p>Unable to determine your location based on IP address. Status: ' . (isset($geo_data->message) ? esc_html($geo_data->message) : 'Unknown') . '</p>';
        $output .= '</div>';
        return $output;
    }

    $latitude  = $geo_data->lat;
    $longitude = $geo_data->lon;
    $city      = isset( $geo_data->city ) ? $geo_data->city : 'Your Location';
    $region    = isset( $geo_data->regionName ) ? $geo_data->regionName : '';
    $country   = isset( $geo_data->country ) ? $geo_data->country : '';

    // 3. Fetch weather data from OpenWeatherMap
    $weather_url = "https://api.openweathermap.org/data/2.5/weather?lat={$latitude}&lon={$longitude}&appid=" . $owm_api_key . "&units={$atts['units']}&lang={$atts['lang']}";
    $weather_data = lwsc_fetch_data_from_api( $weather_url, 'lwsc_weather_cache_' . md5("{$latitude}-{$longitude}-{$atts['units']}-{$atts['lang']}"), 600 ); // Cache for 10 minutes

    if ( ! $weather_data || ! isset( $weather_data->main->temp ) ) {
        $output .= '<p>Could not retrieve weather data from OpenWeatherMap. Please try again later.</p>';
        $output .= '</div>';
        return $output;
    }

    // Prepare weather information
    $temperature   = round( $weather_data->main->temp );
    $feels_like    = round( $weather_data->main->feels_like );
    $description   = ucwords( $weather_data->weather[0]->description );
    $icon_code     = $weather_data->weather[0]->icon;
    $icon_url      = "http://openweathermap.org/img/wn/{$icon_code}@2x.png";
    $humidity      = $weather_data->main->humidity;
    $wind_speed    = $weather_data->wind->speed;
    $units_display = ( $atts['units'] === 'metric' ) ? '&deg;C' : '&deg;F';
    $wind_units    = ( $atts['units'] === 'metric' ) ? 'm/s' : 'mph';

    // Build the HTML output
    $output .= '<div class="weather-card">';
    $output .= '<h2>Weather in ' . esc_html( $city );
    if ( $region ) {
        $output .= ', ' . esc_html( $region );
    }
    if ( $country ) {
        $output .= ', ' . esc_html( $country );
    }
    $output .= '</h2>';
    $output .= '<img src="' . esc_url( $icon_url ) . '" alt="' . esc_attr( $description ) . '" class="weather-icon">';
    $output .= '<p class="temperature">' . esc_html( $temperature ) . $units_display . '</p>';
    $output .= '<p class="description">' . esc_html( $description ) . '</p>';
    $output .= '<p>Feels like: ' . esc_html( $feels_like ) . $units_display . '</p>';
    $output .= '<p>Humidity: ' . esc_html( $humidity ) . '%</p>';
    $output .= '<p>Wind: ' . esc_html( $wind_speed ) . ' ' . esc_html( $wind_units ) . '</p>';
    $output .= '</div>';
    $output .= '</div>';

    return $output;
}
add_shortcode( 'local_weather', 'lwsc_display_local_weather_shortcode' );

/**
 * Helper function to get the user's IP address, accounting for proxies.
 *
 * @return string|false User's IP address or false if not found.
 */
function lwsc_get_user_ip() {
    if ( ! empty( $_SERVER['HTTP_CLIENT_IP'] ) ) {
        // Check for shared internet/proxy IP
        $ip = $_SERVER['HTTP_CLIENT_IP'];
    } elseif ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
        // Check for IPs passed by proxies (can be a comma-separated list)
        $ip = explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] )[0];
    } elseif ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
        // Get the remote address
        $ip = $_SERVER['REMOTE_ADDR'];
    } else {
        $ip = false;
    }
    return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : false;
}

/**
 * Helper function to fetch data from an API with caching.
 *
 * @param string $url The API endpoint URL.
 * @param string $cache_key Unique key for the cache.
 * @param int    $expiration Cache expiration time in seconds.
 * @return object|false Decoded JSON object or false on failure.
 */
function lwsc_fetch_data_from_api( $url, $cache_key, $expiration ) {
    $data = get_transient( $cache_key );

    if ( false === $data ) {
        $response = wp_remote_get( $url );

        if ( is_wp_error( $response ) ) {
            error_log( 'Local Weather Shortcode API Error: ' . $response->get_error_message() );
            return false;
        }

        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body );

        if ( ! $data ) {
            error_log( 'Local Weather Shortcode: Failed to decode JSON from ' . $url );
            return false;
        }

        set_transient( $cache_key, $data, $expiration );
    }

    return $data;
}

/**
 * Enqueue plugin styles.
 */
function lwsc_enqueue_styles() {
    wp_enqueue_style( 'local-weather-shortcode-style', plugin_dir_url( __FILE__ ) . 'style.css' );
}
add_action( 'wp_enqueue_scripts', 'lwsc_enqueue_styles' );

