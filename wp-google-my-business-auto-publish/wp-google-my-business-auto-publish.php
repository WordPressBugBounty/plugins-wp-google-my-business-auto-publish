<?php

/*
*		Plugin Name: Auto Publish for Google My Business
*		Plugin URI: https://www.northernbeacheswebsites.com.au
*		Description: Publish your latest posts to Google My Business automatically. 
*		Version: 3.18
*		Author: Martin Gibson
*		Text Domain: auto-publish-for-google-my-business  
*		Support: https://www.northernbeacheswebsites.com.au/contact
*		Licence: GPL2
*/

if ( ! defined( "ABSPATH" ) ) {
    exit;
}

define( "WP_GOOGLE_MY_BUSINESS_AUTO_PUBLISH_CLIENT_ID", "979275334189-mqphf6kpvpji9km7i6pm0sq5ddvfoa60.apps.googleusercontent.com" );
define( "WP_GOOGLE_MY_BUSINESS_AUTO_PUBLISH_CLIENT_SECRET", "hENqfr4whG7qs5QxSSzOa9_s" );
define( "WP_GOOGLE_MY_BUSINESS_AUTO_PUBLISH_REDIRECT_URI", "https://plugins.northernbeacheswebsites.com.au/redirectgoogle/" );

/**
* Truncate a string to a number of characters (not bytes) so multibyte UTF-8 characters are never split
*/
function wp_google_my_business_auto_publish_truncate( $string, $length ) {
    //mb_substr is polyfilled by WordPress core when the mbstring extension isn't available
    return mb_substr( (string) $string, 0, $length, 'UTF-8' );
}

/**
* JSON encode a request body, returns false if encoding fails
* wp_json_encode also repairs invalid UTF-8, it was added in WordPress 4.1 so fall back to json_encode
*/
function wp_google_my_business_auto_publish_json_encode( $data ) {
    return function_exists( 'wp_json_encode' ) ? wp_json_encode( $data ) : json_encode( $data );
}

/**
* Build a plain text, admin facing message from a failed Google API (or OAuth) response.
* Handles WP_Error transport failures, the standard Google error object (including validation
* details), OAuth token errors and unknown response bodies. The result is plain text and must
* still be escaped on output.
*/
function wp_google_my_business_auto_publish_format_api_error( $response ) {

    //the request never reached google (dns, timeout, ssl etc.)
    if ( is_wp_error( $response ) ) {
        return sanitize_text_field( sprintf( __( 'Could not connect to Google: %s', 'wp-google-my-business-auto-publish' ), $response->get_error_message() ) );
    }

    $status = (int) wp_remote_retrieve_response_code( $response );
    $decodedBody = json_decode( wp_remote_retrieve_body( $response ), true );

    $messageParts = array();

    if ( $status ) {
        $messageParts[] = (string) $status;
    }

    if ( is_array( $decodedBody ) && isset( $decodedBody['error'] ) && is_array( $decodedBody['error'] ) ) {

        //standard google api error object
        $error = $decodedBody['error'];

        if ( ! empty( $error['status'] ) && is_scalar( $error['status'] ) ) {
            $messageParts[] = sanitize_text_field( $error['status'] );
        }
        if ( ! empty( $error['message'] ) && is_scalar( $error['message'] ) ) {
            $messageParts[] = sanitize_text_field( $error['message'] );
        }

        //validation details, e.g. which field was rejected and why
        if ( ! empty( $error['details'] ) && is_array( $error['details'] ) ) {

            $detailMessages = array();

            foreach ( $error['details'] as $detailGroup ) {

                if ( ! is_array( $detailGroup ) ) {
                    continue;
                }

                //google my business specific validation errors
                if ( ! empty( $detailGroup['errorDetails'] ) && is_array( $detailGroup['errorDetails'] ) ) {
                    foreach ( $detailGroup['errorDetails'] as $errorDetail ) {
                        $detailMessages[] = wp_google_my_business_auto_publish_format_api_error_detail(
                            $errorDetail,
                            'message',
                            isset( $errorDetail['additionalValue'] ) ? $errorDetail['additionalValue'] : ''
                        );
                    }
                }

                //generic google.rpc.BadRequest field violations
                if ( ! empty( $detailGroup['fieldViolations'] ) && is_array( $detailGroup['fieldViolations'] ) ) {
                    foreach ( $detailGroup['fieldViolations'] as $fieldViolation ) {
                        $detailMessages[] = wp_google_my_business_auto_publish_format_api_error_detail( $fieldViolation, 'description', '' );
                    }
                }
            }

            $detailMessages = array_unique( array_filter( $detailMessages ) );

            if ( ! empty( $detailMessages ) ) {
                $messageParts[] = '- ' . implode( '; ', $detailMessages );
            }
        }

    } elseif ( is_array( $decodedBody ) && isset( $decodedBody['error'] ) && is_scalar( $decodedBody['error'] ) ) {

        //oauth token endpoint error e.g. {"error":"invalid_grant","error_description":"Token has been expired or revoked."}
        $messageParts[] = sanitize_text_field( $decodedBody['error'] );

        if ( ! empty( $decodedBody['error_description'] ) && is_scalar( $decodedBody['error_description'] ) ) {
            $messageParts[] = sanitize_text_field( $decodedBody['error_description'] );
        }

    } else {

        //unknown body (often an html error page) so fall back to the http reason phrase
        $reasonPhrase = wp_remote_retrieve_response_message( $response );

        if ( $reasonPhrase !== '' ) {
            $messageParts[] = sanitize_text_field( $reasonPhrase );
        }
    }

    //nothing useful beyond the status code (unexpected structure), so add a readable fallback
    if ( count( $messageParts ) <= 1 ) {
        $reasonPhrase = wp_remote_retrieve_response_message( $response );
        $messageParts[] = $reasonPhrase !== '' ? sanitize_text_field( $reasonPhrase ) : __( 'Unknown error from Google', 'wp-google-my-business-auto-publish' );
    }

    $message = trim( implode( ' ', array_unique( $messageParts ) ) );

    //authentication problems are fixed by reconnecting, so say so
    if ( 401 === $status ) {
        $message .= ' ' . __( '- please reconnect your Google account from the Connect tab.', 'wp-google-my-business-auto-publish' );
    }

    return $message;
}

/**
* Format a single validation detail from a Google error response
*/
function wp_google_my_business_auto_publish_format_api_error_detail( $detail, $messageKey, $additionalValue ) {

    if ( ! is_array( $detail ) ) {
        return '';
    }

    $detailParts = array();

    if ( ! empty( $detail['field'] ) && is_scalar( $detail['field'] ) ) {
        $detailParts[] = sanitize_text_field( $detail['field'] ) . ':';
    }
    if ( ! empty( $detail[ $messageKey ] ) && is_scalar( $detail[ $messageKey ] ) ) {
        $detailParts[] = sanitize_text_field( $detail[ $messageKey ] );
    }
    if ( is_scalar( $additionalValue ) && '' !== (string) $additionalValue ) {
        $detailParts[] = '(' . sanitize_text_field( $additionalValue ) . ')';
    }

    return implode( ' ', $detailParts );
}

/**
* Record an API error so it can be shown later in the same request and written to the PHP error log.
* Call with no arguments to get the most recent error recorded during this request.
*/
function wp_google_my_business_auto_publish_api_error( $context = null, $message = null ) {

    static $lastError = '';

    if ( null === $context ) {
        return $lastError;
    }

    $lastError = $message;

    error_log( 'Auto Publish for Google My Business - ' . $context . ': ' . $message );

    return $message;
}

/**
* The most recent API error from this request, or a generic fallback if none was recorded
*/
function wp_google_my_business_auto_publish_last_api_error_text() {
    $lastError = wp_google_my_business_auto_publish_api_error();
    return $lastError !== '' ? $lastError : __( 'Unknown error, please try reconnecting your Google account from the Connect tab.', 'wp-google-my-business-auto-publish' );
}

/**
* Message shown when there is no valid access token
*/
function wp_google_my_business_auto_publish_not_connected_message() {
    $lastError = wp_google_my_business_auto_publish_api_error();
    $message = __( 'Not connected to Google - please reconnect your Google account from the Connect tab.', 'wp-google-my-business-auto-publish' );
    return $lastError !== '' ? $message . ' (' . $lastError . ')' : $message;
}

/**
* 
*
*
* Gets version number of plugin
*/
function wp_google_my_business_auto_publish_get_version() {
	if ( ! function_exists( 'get_plugins' ) )
        require_once( ABSPATH . 'wp-admin/includes/plugin.php' );
	$plugin_folder = get_plugins( '/' . plugin_basename( dirname( __FILE__ ) ) );
	$plugin_file = basename( ( __FILE__ ) );
	return $plugin_folder[$plugin_file]['Version'];
}
/**
* 
*
*
* Create admin menu and add it to a global variable so that admin styles/scripts can hook into it
*/
add_action( 'admin_menu', 'wp_google_my_business_auto_publish_add_admin_menu' );
add_action( 'admin_init', 'wp_google_my_business_auto_publish_settings_init' );

function wp_google_my_business_auto_publish_add_admin_menu(  ) { 
    $menu_icon_svg = 'data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0idXRmLTgiPz48c3ZnIHZlcnNpb249IjEuMiIgYmFzZVByb2ZpbGU9InRpbnkiIGlkPSJMYXllcl8xIiB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHhtbG5zOnhsaW5rPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5L3hsaW5rIiB4PSIwcHgiIHk9IjBweCIgdmlld0JveD0iMCAwIDIwIDIwIiB4bWw6c3BhY2U9InByZXNlcnZlIj48cGF0aCBmaWxsPSIjOUVBM0E3IiBkPSJNMTcuNywxSDIuM0MxLjYsMSwxLDEuNiwxLDIuM3YxNS40QzEsMTguNCwxLjYsMTksMi4zLDE5aDE1LjNjMC43LDAsMS4zLTAuNiwxLjMtMS4zVjIuM0MxOSwxLjYsMTguNCwxLDE3LjcsMXogTTE1LjksMTIuNmMtMC4zLDAuNy0wLjcsMS4zLTEuMiwxLjljLTAuOSwxLTIsMS42LTMuNCwxLjhjLTAuMiwwLTAuNCwwLTAuNiwwLjFjLTAuMywwLTAuNiwwLTAuOCwwYy0xLjMsMC0yLjUtMC40LTMuNi0xLjJjLTAuOS0wLjctMS42LTEuNS0yLjEtMi41Yy0wLjMtMC41LTAuNC0xLjEtMC41LTEuN0MzLjYsOS44LDMuNyw4LjcsNC4yLDcuNmMwLjMtMC43LDAuNy0xLjQsMS4zLTJjMC40LTAuNCwwLjgtMC44LDEuMi0xLjFjMC44LTAuNSwxLjctMC45LDIuNi0xYzEuNS0wLjIsMi45LDAsNC4yLDAuOEMxMy44LDQuNiwxNCw0LjcsMTQuMyw1YzAuMSwwLjEsMC4xLDAuMiwwLDAuM2MwLDAtMC4xLDAuMS0wLjEsMC4xYy0wLjQsMC40LTAuOCwwLjgtMS4zLDEuM2MtMC4yLDAuMi0wLjIsMC4yLTAuNCwwYy0wLjctMC41LTEuNC0wLjgtMi4yLTAuOGMtMSwwLTEuOSwwLjMtMi42LDFjLTAuNiwwLjUtMSwxLjEtMS4yLDEuOEM2LjMsOSw2LjMsOS4zLDYuMyw5LjZjMCwwLjIsMCwwLjMsMCwwLjVjMCwxLDAuNCwxLjgsMSwyLjVjMC40LDAuNSwxLDAuOSwxLjYsMS4xYzAuNiwwLjIsMS4yLDAuMywxLjgsMC4yYzAuNC0wLjEsMC44LTAuMSwxLjItMC4zYzAuOC0wLjMsMS40LTAuOSwxLjctMS43YzAuMS0wLjIsMC4xLTAuMywwLjEtMC41YzAtMC4xLDAtMC4yLTAuMi0wLjNjLTAuMSwwLTAuMywwLTAuNCwwYy0wLjgsMC0xLjUsMC0yLjMsMGMtMC4xLDAtMC4zLDAtMC40LDBjLTAuMSwwLTAuMi0wLjEtMC4yLTAuMmMwLTAuMSwwLTAuMiwwLTAuM2MwLTAuNSwwLTEsMC0xLjVjMC0wLjEsMC0wLjEsMC0wLjJjMC0wLjIsMC4xLTAuMywwLjMtMC4zYzAuMSwwLDAuMiwwLDAuNCwwYzAuOCwwLDEuNiwwLDIuNCwwYzAuOCwwLDEuNSwwLDIuMywwYzAuMSwwLDAuMiwwLDAuMywwYzAuMywwLDAuNCwwLjEsMC40LDAuNEMxNi40LDEwLjQsMTYuNCwxMS41LDE1LjksMTIuNnoiLz48L3N2Zz4=';
    
    global $wp_google_my_business_auto_publish_settings_page;
    
	$wp_google_my_business_auto_publish_settings_page = add_menu_page( 'Auto Publish for Google My Business', 'Auto Publish for Google My Business', 'manage_options', 'wp_google_my_business_auto_publish', 'wp_google_my_business_auto_publish_options_page',$menu_icon_svg);
}
/**
* 
*
*
* Gets, sets and renders options
*/
require('inc/options-output.php');
/**
* 
*
*
* Output the wrapper of the settings page and call the sections
*/
function wp_google_my_business_auto_publish_options_page() { 
    require('inc/options-page-wrapper.php');
}
/**
* 
*
*
* Include review shortcode
*/
require('inc/review-shortcode.php');
/**
* 
*
*
* Function that displays settings tab content
*/
function wp_google_my_business_auto_publish_tab_content($tabName) {
    
    //get options    
    $options = get_option( 'wp_google_my_business_auto_publish_settings' );  
    
    ?>
    <div class="tab-content" id="<?php echo esc_attr($tabName); ?>">
        <div class="meta-box-sortables ui-sortable">
            <div class="postbox">
                <div class="inside">
                    
                    
                    <?php if($tabName == 'googleBusinessHelpPage') { ?>
                
                <div id="accordion">
                    
                    
                    <h3><i class="fa fa-question-circle-o" aria-hidden="true"></i> <?php _e('How do I connect my website to my Gooogle My Business page', 'wp-google-my-business-auto-publish' ); ?></h3>
                    <div>
                        
                        <?php _e('First, go to the <a class="open-tab" href="#googleConnect">Connect</a> tab to and click the "Connect with Google My Business" button. You will be prompted to give your website permission to send posts to Google My Business, please click allow. The page will refresh and go to the <a class="open-tab" href="#googleAccountSelect">Account Select</a> tab. Here you need to select the account you want to share to - most people will only have just 1 account so just select this one and press "Save All Settings". Now you will need to actually select the location/business on the <a class="open-tab" href="#googleLocationSelect">Location Select</a> tab. Once you have done this press the "Save All Settings" button and that\'s it!', 'wp-google-my-business-auto-publish' ); ?>
                        
                    </div>
                    
                    
                    <h3><i class="fa fa-question-circle-o" aria-hidden="true"></i> <?php _e('How do posts/pages/custom post types get shared to Google My Business', 'wp-google-my-business-auto-publish' ); ?></h3>
                    <div>
                        
                        <?php _e('Firstly, make sure that on the <a class="open-tab" href="#googleBusinessSharingOptionsPage">Sharing Options</a> tab that you have enabled the post/page/custom post types you want to share with Google My Business. When you publish/schedule a post/page/custom post from WordPress the content sent to Google is the "Default Share Message" set in the <a class="open-tab" href="#googleBusinessSharingOptionsPage">plugin settings</a>, you can change this to whatever you want and you can use the handy shortcodes as well which insert dynamic post content. This can be overided on the actual post/page/custom post page as well using the meta box. The post/page/custom post link is sent to Google My Business as the call to action, this call to action button text can be changed as well. If your post has a featured image (the featured image is not an image in your post content it is the WordPress featured image) this will be sent to Google as well. If a post has been successfully shared you will see the share event in the metabox or on the all post/page/custom post page. You can also view and remove Google My Business posts from the <a class="open-tab" href="#googleBusinessManagePosts">Manage Posts</a> tab.', 'wp-google-my-business-auto-publish' ); ?>
                        
                    </div>
                    
                    
                    
                    <h3><i class="fa fa-question-circle-o" aria-hidden="true"></i> <?php _e('Can I share stuff on Google Plus', 'wp-google-my-business-auto-publish' ); ?></h3>
                    <div>
                        
                        <?php _e('No, this plugin is specifically for Google My Business. There are good plugins already available on <a target="_blank" href="https://wordpress.org/plugins/">WordPress</a> which enable you to share on Google Plus.', 'wp-google-my-business-auto-publish' ); ?>
                        
                    </div>
                    
                    <h3><i class="fa fa-question-circle-o" aria-hidden="true"></i> <?php _e('I just added an account or location but it is not showing on the account or location tab', 'wp-google-my-business-auto-publish' ); ?></h3>
                    <div>
                        
                        <?php _e('To make things load faster we temporarily store your location and account data for 7 days. If you just recently added a location or account, please re-authenticate from the <a class="open-tab" href="#googleConnect">Connect</a> tab and you should see your new accounts/locations.', 'wp-google-my-business-auto-publish' ); ?>
                        
                    </div>

                    <h3><i class="fa fa-question-circle-o" aria-hidden="true"></i> <?php _e('How do I delete all the plugin settings?', 'wp-google-my-business-auto-publish' ); ?></h3>
                    <div>
                        
                        <?php _e('Please click <a data-nonce="'.wp_create_nonce( 'delete_gmb_settings' ).'" id="clear-all-settings-button" href="#">here</a>.', 'wp-google-my-business-auto-publish' ); ?>
                        
                    </div>



                    <h3><i class="fa fa-question-circle-o" aria-hidden="true"></i> <?php _e('How do I make reviews left aligned using the shortcode?', 'wp-google-my-business-auto-publish' ); ?></h3>
                    <div>
                        
                        <?php _e('You need to insert CSS onto your site to make it left aligned. The following code should do it: <code>.gmb-review {text-align: left !important;} .gmb-reviews .slick-dots {text-align: left !important;}</code> additional styling may be necessary depending on your theme.', 'wp-google-my-business-auto-publish' ); ?>
                        
                    </div>


                    <h3><i class="fa fa-question-circle-o" aria-hidden="true"></i> <?php _e('Images are not being shared to Google My Business?', 'wp-google-my-business-auto-publish' ); ?></h3>
                    <div>
                        
                        <?php _e('Google My Business has an unusual image requirements and we enforce these requirements in the plugin. If your image does not meet Google\'s standards we will still share the post but it will just have no image. You need to make sure that the width AND height of the image is at least 250px AND the file size is greater then 10kb. Please ensure the file type of your image is standard like a jpg or png. If you are absolutely sure your image meets these requirements and it still is not being shared please raise a support request.', 'wp-google-my-business-auto-publish' ); ?>
                        
                    </div>



                    
                    <h3><i class="fa fa-question-circle-o" aria-hidden="true"></i> <?php _e('I am having issues with the plugin, what can I Do', 'wp-google-my-business-auto-publish' ); ?></h3>
                    <div>
                        
                        
                        <?php _e('Please visit the <a target="_blank" href="https://wordpress.org/support/plugin/wp-google-my-business-auto-publish">forum</a>. <strong style="color: red !important;">Before writing on the forum make sure you have the latest version of this plugin installed and it would be a good idea to also make sure you have the latest version of WordPress and make sure your post has the below diagnostic information otherwise I won\'t respond.</strong> Please be specific and screenshots often say a thousand words so please try and do this. I will try and resolve your issue from my end however sometimes I can\'t replicate every issue and in these circumstances I may ask you to provide access to your WordPress install so I can properly diagnose things. ', 'wp-google-my-business-auto-publish' ); ?>
                        
                        
                        
                        
                        
                        
                        <p><code><?php echo 'PHP Version: <strong>'.esc_html(phpversion()).'</strong>'; ?></br>
                        <?php echo 'Wordpress Version: <strong>'.esc_html(get_bloginfo('version')).'</strong>'; ?></br>
                        Plugin Version: <strong><?php echo esc_html(wp_google_my_business_auto_publish_get_version()); ?></strong></br>
                    
                        <?php if(isset($_SERVER['HTTPS'])) {
                            echo 'HTTP OR HTTPS: <strong>HTTPS</strong></br>';   
                        } else {
                            echo 'HTTP OR HTTPS: <strong>HTTP</strong></br>';     
                        }
                        
                        ?>
                                                  
                                                  
                        
            

                        Active Plugins:</br> 
                        <?php 

                        $active_plugins = get_option('active_plugins');
                        $plugins = get_plugins();
                        $activated_plugins = array();

                        foreach ($active_plugins as $plugin){           
                            array_push($activated_plugins, $plugins[$plugin]);     
                        } 

                        foreach ($activated_plugins as $key){  
                            echo '<strong>'.esc_html($key['Name']).'</strong></br>';
                        }


                        //lets try and output location info
                        if( get_transient('wp_google_my_business_auto_publish_locations') ){

                            echo 'Location Information:</br>';

                            $locations = get_transient('wp_google_my_business_auto_publish_locations');

                            foreach($locations as $location){

                                if(array_key_exists('locationState',$location)){
                                    echo '<strong>'.esc_html($location['title']).'</strong> '.esc_html(json_encode($location['locationState'])).'</br>';
                                } else {
                                    echo '<strong>'.esc_html($location['title']).'</strong></br>';
                                }

                                
                            }

                        }

                        ?></code></p>
  
                    </div>
                    
                </div>
                
                <?php } elseif($tabName == 'googleBusinessPostNow'){ ?>
                    
                    <div class="post-to-google-form">
                    
                        <?php echo wp_google_my_business_auto_publish_create_edit_form('','https://','LEARN_MORE','',"STANDARD",'','',''); ?>
                        
                        
                        <ul id="post-now-locations-list">

                        <?php
                        
                        if(isset($options['wp_google_my_business_auto_publish_default_locations'])){
                            $selectedItems = $options['wp_google_my_business_auto_publish_default_locations'];        
                            $selectedItems = explode(",",$selectedItems);     
                        } else {
                            $selectedItems = array();    
                        }                                            
                                                                                                        
                                                                    
                        echo wp_google_my_business_auto_publish_render_location_list_items($selectedItems);     
                                         
                        ?>                                            
                        </ul>                                           
                        
                        <p><button id="post-now" data-nonce="<?php echo wp_create_nonce( 'post_now_to_google' ); ?>" class="button button-primary google-business-save-settings"><i class="fa fa-paper-plane" aria-hidden="true"></i> <?php _e('Post Now', 'wp-google_business-auto_publish' ); ?></button></p>
                        
                    </div>    
                
                <?php } elseif($tabName == 'googleBusinessManagePosts'){ ?>
                    <div class="manage-google-posts">
                        
                        
                        
                        <?php
                        //loop through manage posts
                        $enabledLocations = ( is_array( $options ) && isset( $options['wp_google_my_business_auto_publish_location_selection'] ) ) ? $options['wp_google_my_business_auto_publish_location_selection'] : '';
                        //explode on an empty string returns array(''), so strip out empty values
                        $enabledLocationsAsArray = array_filter( array_map( 'trim', explode( ",", $enabledLocations ) ) );
                        $locationData = wp_google_my_business_auto_publish_get_specific_location();

                        foreach($enabledLocationsAsArray as $location){

                            //skip locations that no longer exist on the google account
                            if ( ! isset( $locationData[$location] ) ) {
                                continue;
                            }

                        ?>                                              
 
                            <h3><?php echo esc_html($locationData[$location]); ?></h3>

                            <table class="manage-google-posts-table">
                                <thead>
                                    <tr>
                                        <th><?php _e('Post Content', 'wp-google_business-auto_publish' ); ?></th>
                                        <th><?php _e('Google Post Link', 'wp-google_business-auto_publish' ); ?></th>

                                        <th><?php _e('Call To Action Link', 'wp-google_business-auto_publish' ); ?></th>

                                        <th><?php _e('Post Image', 'wp-google_business-auto_publish' ); ?></th>

                                        <th><?php _e('Post Created', 'wp-google_business-auto_publish' ); ?></th>
                                        <th><?php _e('Post Updated', 'wp-google_business-auto_publish' ); ?></th>
                                        <th><?php _e('Manage Post', 'wp-google_business-auto_publish' ); ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php

                                //get posts
                                $response = wp_remote_get( 'https://mybusiness.googleapis.com/v4/'.$location.'/localPosts', array(
                                    'headers' => array(
                                        'Authorization' => 'Bearer '.wp_google_my_business_auto_publish_get_access_token(),
                                    ),
                                ));


                                if ( 200 == wp_remote_retrieve_response_code( $response ) ) {
                                    $decodedBody = json_decode(preg_replace('/("\w+"):(\d+(\.\d+)?)/', '\\1:"\\2"', $response['body']), true); 


                                    if(!empty($decodedBody['localPosts'])){
                                        foreach($decodedBody['localPosts'] as $googlePost){

                                            echo '<tr>';
    
    
                                                $createdDateTime = $googlePost['createTime'];
                                                $createdDateTime = strtotime($createdDateTime);
                                                $createdDateTime = date(get_option('date_format').' '.get_option('time_format'),$createdDateTime);
    
                                                $updatedDateTime = $googlePost['updateTime'];
                                                $updatedDateTime = strtotime($updatedDateTime);
                                                $updatedDateTime = date(get_option('date_format').' '.get_option('time_format'),$updatedDateTime);
    
                                                echo '<td><span class="post-content">'.esc_html($googlePost['summary']).'</span></td>';
                                                echo '<td class="post-link"><a target="_blank" href="'.esc_url($googlePost['searchUrl']).'"><i class="fa fa-link" aria-hidden="true"></i></a></td>';
    
                                                echo '<td class="cta-link">';
                                                if(isset($googlePost['callToAction']['url'])){
    
                                                    echo '<a target="_blank" href="'.esc_url($googlePost['callToAction']['url']).'"><i class="fa fa-link" aria-hidden="true"></i></a>';
    
                                                    $postLinkData = $googlePost['callToAction']['url'];
                                                    $postActionData = $googlePost['callToAction']['actionType'];    
    
                                                } else {
                                                    $postLinkData = '';
                                                    $postActionData = '';    
                                                } 
    
    
                                                echo '</td>';
    
    
                                                echo '<td class="post-image">';
                                                if(isset($googlePost['media']) && $googlePost['media'][0]['mediaFormat'] == 'PHOTO'){
    
                                                    echo '<a target="_blank" href="'.esc_url($googlePost['media'][0]['googleUrl']).'"><img style="object-fit: cover;" src="'.esc_url($googlePost['media'][0]['googleUrl']).'" height="50" width="50"></a>'; 
    
                                                    $postImage = $googlePost['media'][0]['googleUrl'];
    
                                                } else {
                                                    $postImage = '';    
                                                }
    
                                                echo '</td>';
    
                                                echo '<td class="post-created">'.esc_html($createdDateTime).'</td>';
                                                echo '<td class="post-updated">'.esc_html($updatedDateTime).'</td>';
    
                                                echo '<td class="manage-post">';
    
                                                echo '<a style="margin-right:10px;" class="delete-google-post" data-nonce="'.wp_create_nonce( 'delete_post_on_google' ).'" data="'.esc_attr($googlePost['name']).'" href="#"><i  class="fa fa-trash" aria-hidden="true"></i></a>';
    
                                                //do event check
                                                if(isset($googlePost['event'])){
    
                                                    $postEventName = $googlePost['event']['title'];
    
                                                    //May 9, 2018 03:47
                                                    //strtotime("2014-01-01 00:00:01")
    
                                                    $postEventStart = strtotime($googlePost['event']['schedule']['startDate']['year'].'-'.$googlePost['event']['schedule']['startDate']['month'].'-'.$googlePost['event']['schedule']['startDate']['day'].' '.$googlePost['event']['schedule']['startTime']['hours'].':'.$googlePost['event']['schedule']['startTime']['minutes']);
    
                                                    $postEventEnd = strtotime($googlePost['event']['schedule']['endDate']['year'].'-'.$googlePost['event']['schedule']['endDate']['month'].'-'.$googlePost['event']['schedule']['endDate']['day'].' '.$googlePost['event']['schedule']['endTime']['hours'].':'.$googlePost['event']['schedule']['endTime']['minutes']);
    
    
                                                    $postEventStart = date('F j, Y h:i',$postEventStart);
                                                    $postEventEnd = date('F j, Y h:i',$postEventEnd);
    
                                                } else {
                                                    $postEventName = '';
                                                    $postEventStart = '';
                                                    $postEventEnd = '';    
                                                }
    
    
    
                                                echo '<a data-nonce="'.wp_create_nonce( $googlePost['name'] ).'" class="edit-google-post" data="'.esc_attr($googlePost['name']).'"         
    
                                                data-postContent="'.esc_attr($googlePost['summary']).'"
                                                data-postLink="'.esc_attr($postLinkData).'"
                                                data-postAction="'.esc_attr($postActionData).'"
                                                data-postImage="'.esc_attr($postImage).'"
                                                data-makeAnEvent="'.esc_attr($googlePost['topicType']).'"
                                                data-eventName="'.esc_attr($postEventName).'"
                                                data-eventStart="'.esc_attr($postEventStart).'"
                                                data-eventEnd="'.esc_attr($postEventEnd).'"
    
                                                href="#"><i class="fa fa-pencil-square-o" aria-hidden="true"></i></a>';
    
                                                echo '</td>';
    
                                            echo '</tr>';    
    
                                        }
                                    } else {
                                        echo '<tr><td colspan="7">'.esc_html__( 'No posts found for this location.', 'wp-google-my-business-auto-publish' ).'</td></tr>';
                                    }


                                } else {
                                    //show why the posts couldn't be loaded rather than an empty table
                                    echo '<tr><td colspan="7" style="color: #d63638;">'.esc_html( wp_google_my_business_auto_publish_api_error( 'list posts', wp_google_my_business_auto_publish_format_api_error( $response ) ) ).'</td></tr>';
                                }


                                ?>                                            


                                </tbody>

                            </table>
                        
  
                        <?php } //end for each account ?>      
                        
                        
     
                    </div>
                <?php } else {  ?>
                    
                    
                    

                    <!--table-->
                    <table class="form-table">


                        <!--fields-->
                        <?php
                        settings_fields($tabName);
                        do_settings_sections($tabName);
                        ?>

                        <button type="submit" name="submit" id="submit" class="button button-primary google-business-save-settings"><i class="fa fa-check-square" aria-hidden="true"></i> <?php _e('Save All Settings', 'wp-google_business-auto_publish' ); ?></button>


                    </table>

                <?php } ?>

                </div> <!-- .inside -->
            </div> <!-- .postbox -->                      
        </div> <!-- .meta-box-sortables --> 
    </div> <!-- .tab-content -->     
    <?php
}
/**
* 
*
*
* Load admin styles and scripts
*/
function wp_google_my_business_auto_publish_register_admin($hook)
{
    
    //get settings page
    global $wp_google_my_business_auto_publish_settings_page;
    
    if(in_array($hook, array('post.php', 'post-new.php' , 'edit.php') )){
        
        //scripts
        wp_enqueue_script( 'moment-wp-google-auto-publish', plugins_url( '/inc/external/moment.min.js', __FILE__ ), array( 'jquery'));
        wp_enqueue_script( 'timedatepicker-script', plugins_url( '/inc/external/bootstrap-datetimepicker.min.js', __FILE__ ), array( 'jquery'),'4.17.47',true);
        wp_enqueue_script( 'custom-admin-post-script', plugins_url( '/inc/postscript.js', __FILE__ ), array( 'jquery'),wp_google_my_business_auto_publish_get_version());
        
        //styles
        wp_enqueue_style( 'timedatepicker-style', plugins_url( '/inc/external/bootstrap-datetimepicker.min.css', __FILE__ ));
        wp_enqueue_style( 'font-awesome-icons', plugins_url( '/inc/external/font-awesome.min.css', __FILE__ ));
        wp_enqueue_style( 'custom-style', plugins_url( '/inc/poststyle.css', __FILE__ ), array(),wp_google_my_business_auto_publish_get_version()); 

    } elseif($wp_google_my_business_auto_publish_settings_page == $hook){
        
        //scripts
        wp_enqueue_script( 'slick', plugins_url( '/inc/external/slick.min.js', __FILE__ ), array( 'jquery'),1.9);
        wp_enqueue_script( 'custom-admin-script', plugins_url( '/inc/adminscript.js', __FILE__ ), array( 'jquery','wp-color-picker' ),wp_google_my_business_auto_publish_get_version());
        wp_enqueue_script('jquery-ui-accordion');
        wp_enqueue_script('jquery-ui-tabs');
        wp_enqueue_script('jquery-form');
        wp_enqueue_script( 'moment-wp-google-auto-publish', plugins_url( '/inc/external/moment.min.js', __FILE__ ), array( 'jquery'));
        wp_enqueue_script( 'timedatepicker-script', plugins_url( '/inc/external/bootstrap-datetimepicker.min.js', __FILE__ ), array( 'jquery'));
        
        wp_enqueue_media(); 
        wp_enqueue_script('read-more-gmb', plugins_url('/inc/external/readmore.min.js', __FILE__ ), array( 'jquery'));
 
        //styles
        wp_enqueue_style( 'custom-admin-style', plugins_url( '/inc/adminstyle.css', __FILE__ ),array(),wp_google_my_business_auto_publish_get_version());
        wp_enqueue_style( 'custom-frontend-style', plugins_url( '/inc/frontendstyle.css', __FILE__ ),array(),wp_google_my_business_auto_publish_get_version());
        wp_enqueue_style( 'font-awesome-icons', plugins_url( '/inc/external/font-awesome.min.css', __FILE__ ));
        wp_enqueue_style( 'timedatepicker-style', plugins_url( '/inc/external/bootstrap-datetimepicker.min.css', __FILE__ )); 
        wp_enqueue_style( 'slick-style', plugins_url( '/inc/external/slick.css', __FILE__ ));

    } else {
        
        return;
    }
  
}
add_action( 'admin_enqueue_scripts', 'wp_google_my_business_auto_publish_register_admin' );
/**
* 
*
*
* Load frontend styles and scripts
*/
function wp_google_my_business_auto_publish_register_frontend(){

    //scripts
    wp_register_script( 'slick', plugins_url( '/inc/external/slick.min.js', __FILE__ ), array( 'jquery'),1.9);
    wp_register_script( 'custom-frontend-script', plugins_url( '/inc/frontendscript.js', __FILE__ ), array( 'jquery'),wp_google_my_business_auto_publish_get_version());
    wp_register_script('read-more-gmb', plugins_url('/inc/external/readmore.min.js', __FILE__ ), array( 'jquery'));

    //styles
    wp_register_style( 'custom-frontend-style', plugins_url( '/inc/frontendstyle.css', __FILE__ ),array(),wp_google_my_business_auto_publish_get_version());
    wp_register_style( 'font-awesome-icons', plugins_url( '/inc/external/font-awesome.min.css', __FILE__ ));
    wp_register_style( 'slick-style', plugins_url( '/inc/external/slick.css', __FILE__ ));

}
add_action( 'wp_enqueue_scripts', 'wp_google_my_business_auto_publish_register_frontend' );
/**
* 
*
*
* Add custom links to plugin on plugins page
*/
function wp_google_my_business_auto_publish_plugin_links( $links, $file ) {
   if ( strpos( $file, 'wp-google-my-business-auto-publish.php' ) !== false ) {
      $new_links = array(
               '<a href="https://northernbeacheswebsites.com.au/product/donate-to-northern-beaches-websites/" target="_blank">' . __('Donate') . '</a>',
               '<a href="https://wordpress.org/support/plugin/wp-google-my-business-auto-publish" target="_blank">' . __('Support Forum') . '</a>',
            );
      $links = array_merge( $links, $new_links );
   }
   return $links;
}
add_filter( 'plugin_row_meta', 'wp_google_my_business_auto_publish_plugin_links', 10, 2 );
/**
* 
*
*
* Add settings link to plugin on plugins page
*/
function wp_google_my_business_auto_publish_settings_link( $links ) {
    $settings_link = '<a href="admin.php?page=wp_google_my_business_auto_publish">' . __( 'Settings' ) . '</a>';
    array_unshift( $links, $settings_link );
  	return $links;
}
$plugin = plugin_basename( __FILE__ );
add_filter( "plugin_action_links_$plugin", 'wp_google_my_business_auto_publish_settings_link' );
/**
* 
*
*
* Function to get the posts URL
*/
function wp_google_my_business_auto_publish_posts_page_url() {

    $currentPageUrl = $_SERVER['REQUEST_URI']; 

    $findCurrentPageUrl = strpos($currentPageUrl,"admin.php");

    $trimCurrentPageUrl = substr($currentPageUrl,0,$findCurrentPageUrl)."edit.php";
    
    return $trimCurrentPageUrl;
}

/**
* 
*
*
* Add translation
*/
add_action('plugins_loaded', 'wp_google_my_business_auto_publish_translations');
function wp_google_my_business_auto_publish_translations() {
	load_plugin_textdomain( 'wp-google-my-business-auto-publish', false, dirname( plugin_basename(__FILE__) ) . '/inc/lang/' );
}
/**
* 
*
*
* Add metabox to post
*/
function wp_google_my_business_auto_publish_metabox($postType){

    if( get_option( 'wp_google_my_business_auto_publish_settings' ) ){
        $options = get_option( 'wp_google_my_business_auto_publish_settings' );
        $explodedPostTypes = explode(",",$options['wp_google_my_business_auto_publish_dont_share_types']);
        $explodedPostTypes = array_map('strtolower', $explodedPostTypes);
        
        if(in_array($postType,$explodedPostTypes)) {
            add_meta_box( 'wp_google_my_business_auto_publish_meta_box',__('Auto Publish for Google My Business Settings', 'wp-google-my-business-auto-publish' ), 'wp_google_my_business_auto_publish_build_meta_box',$postType,'side','high');      
        } 
    }
}
add_action( 'add_meta_boxes', 'wp_google_my_business_auto_publish_metabox' );
/**
* 
*
*
* Add callback function to metabox content
*/
function wp_google_my_business_auto_publish_build_meta_box($post) {
    $options = get_option( 'wp_google_my_business_auto_publish_settings' );
    wp_nonce_field( basename( __FILE__ ), 'wp_google_my_business_auto_publish_meta_box_nonce' );

    $current_custom_google_share_message = get_post_meta( $post->ID, '_custom_google_share_message', true );

    $current_custom_google_button = get_post_meta( $post->ID, '_custom_google_button', true );

    $current_dont_share_post_google = get_post_meta( $post->ID, '_dont_share_post_google', true );  

    $current_make_an_event = get_post_meta( $post->ID, '_make_an_event', true );
    
    $current_event_title = get_post_meta( $post->ID, '_event_title', true );
    
    $current_event_start_date_time = get_post_meta( $post->ID, '_event_start_date_time', true );
    
    $current_event_end_date_time = get_post_meta( $post->ID, '_event_end_date_time', true );
    
    $current_location_selection_google = get_post_meta( $post->ID, '_location_selection_google', true );
    

    ?>
    <div class='inside'>

        <p>        
        <?php if($current_dont_share_post_google == "yes") $current_dont_share_post_google_checked = 'checked="checked"'; ?>
        <div id="dont-sent-to-google-checkbox-line">   
        <input data-nonce="<?php echo wp_create_nonce( 'update_google_post_meta' ); ?>" id="dont-sent-to-google-checkbox" <?php if(isset($options['wp_google_my_business_auto_publish_default_share'])){echo 'data="dont-publish-by-default"';}?> type="checkbox" name="dont-share-post-google" value="yes" <?php if(isset($current_dont_share_post_google_checked)){ echo esc_attr($current_dont_share_post_google_checked);} ?>> <?php echo __( 'Don\'t share this post', 'wp-google-my-business-auto-publish' ); ?></div>
        </p>
        
        
        <p class="custom-google-metabox-setting"><?php echo __( 'Custom Share Message:', 'wp-google-my-business-auto-publish' ); ?><br>
            <textarea cols="29" rows="3" name="custom-google-share-message" id="custom-share-message-google"><?php
        
            if(strlen($current_custom_google_share_message)>0) {
            echo esc_attr($current_custom_google_share_message); 
            } elseif (isset($options['wp_google_my_business_auto_publish_default_share_message'])) {
                echo esc_attr($options['wp_google_my_business_auto_publish_default_share_message']);
            } else {
                echo '';
            }  
        
            ?></textarea>
        </p>
    
        
        
        <p class="custom-google-metabox-setting">        
        <?php   
        $values = array('LEARN_MORE' => 'Learn More','BOOK' => 'Book','ORDER' => 'Order','SHOP' => 'Shop','SIGN_UP' => 'Sign Up');
        
        echo __( 'Custom Button:', 'wp-google-my-business-auto-publish' );
        
        echo '<br><select name="custom-google-button" id="custom-button">';
        
        if(strlen($current_custom_google_button)>0){
            $currentButton = $current_custom_google_button; 
        } elseif (isset($options['wp_google_my_business_auto_publish_default_action_type'])){
            $currentButton = $options['wp_google_my_business_auto_publish_default_action_type'];    
        } else {
            $currentButton = 'LEARN_MORE';      
        }
        
        
        foreach($values as $key => $value){
            
            if($key == $currentButton){
                
                $selectValue = 'selected="selected"';
                
            } else {
                $selectValue = '';    
                
            }

            echo '<option value="'.esc_attr($key).'" '.$selectValue.'>'.esc_html($value).'</option>';
            
        }
        
        echo '</select>';
        
        ?>

        </p>



        <p class="custom-google-metabox-setting">        
        <?php if($current_make_an_event == "yes") $current_make_an_event_checked = 'checked="checked"'; ?>
        
        <input id="make-an-event-checkbox" type="checkbox" name="make-an-event" value="yes" <?php if(isset($current_make_an_event_checked)){ echo esc_attr($current_make_an_event_checked);} ?>> <?php echo __( 'Make post an event', 'wp-google-my-business-auto-publish' ); ?>
            
        </p>



        <p class="gmb-event"><?php echo __( 'Event Title:', 'wp-google-my-business-auto-publish' ); ?><br>
            <input  name="event-title"  id="event-title-google" value="<?php
        
            if(strlen($current_event_title)>0) {
            echo esc_attr($current_event_title); 
            } else {
                echo '';
            }  
        
            ?>">
        </p>



        <p class="gmb-event"><?php echo __( 'Event Start:', 'wp-google-my-business-auto-publish' ); ?><br>
            <input class="gmb-timedatepicker" name="event-start-date-time" id="event-start-date-time" value="<?php
        
            if(strlen($current_event_start_date_time)>0) {
            echo esc_attr($current_event_start_date_time); 
            } else {
                echo '';
            }  
        
            ?>">
        </p>

        <p class="gmb-event"><?php echo __( 'Event End:', 'wp-google-my-business-auto-publish' ); ?><br>
            <input class="gmb-timedatepicker" name="event-end-date-time" id="event-end-date-time" value="<?php
        
            if(strlen($current_event_end_date_time)>0) {
            echo esc_attr($current_event_end_date_time); 
            } else {
                echo '';
            }  
        
            ?>">
        </p>


        
        

        <div style="padding-top:5px;" class="custom-google-metabox-setting"><?php echo __( 'Location selection:', 'wp-google-my-business-auto-publish' ); ?><br>
            
            <ul id="post-meta-locations-list">

                <?php
                
                if(metadata_exists('post', $post->ID, '_location_selection_google')){
                    
                    $selectedItems = $current_location_selection_google;        
                    $selectedItems = explode(",",$selectedItems);   
                    
                } elseif(isset($options['wp_google_my_business_auto_publish_default_locations'])){
                    $selectedItems = $options['wp_google_my_business_auto_publish_default_locations'];        
                    $selectedItems = explode(",",$selectedItems);     
                } else {
                    $selectedItems = array();    
                }                                            

                echo wp_google_my_business_auto_publish_render_location_list_items($selectedItems);     

                ?>                                            
            </ul>

            
            
            <input style="display:none;" name="location-selection-google"  id="location-selection-google" value="<?php
        
            if(metadata_exists('post', $post->ID, '_location_selection_google')) {
            echo esc_attr($current_location_selection_google); 
            } elseif(isset($options['wp_google_my_business_auto_publish_default_locations'])) {
                echo $options['wp_google_my_business_auto_publish_default_locations'];     
            } else {
                echo '';    
            }  
        
            ?>">
        </div>


        

        
        <?php if(metadata_exists('post', $post->ID, '_sent_to_google')) {
        echo '<strong>Share History</strong></br>';
                
        foreach(array_reverse((array) get_post_meta($post->ID, '_sent_to_google', true )) as $share){
                echo wp_google_my_business_auto_publish_kses_share_history($share).'</br>';
        }                    
        }

        //show the last share error (e.g. from automatic publishing) so failures aren't silent
        echo wp_google_my_business_auto_publish_render_share_error( $post->ID );
        ?>
        
        <a href="" style="margin-top: 10px;" data="<?php echo $post->ID; ?>" data-nonce="<?php echo wp_create_nonce( 'post_to_google_'.$post->ID ) ?>" class="button send-to-google custom-google-metabox-setting"><?php echo __( 'Share Now', 'wp-google-my-business-auto-publish' ); ?></a>


        <div style="display: none; margin-top:15px;" data-dismissible="disable-done-notice-forever" class="notice notice-success is-dismissible inline gmb-settings-saved">
        <p><?php  _e('Settings saved', 'wp-google-my-business-auto-publish' ); ?></p>       
        </div>
        
        
    </div>
<?php     
}
/**
* 
*
*
* Function to save meta box information
*/
function wp_google_my_business_auto_publish_save_meta_boxes_data($post_id,$post){

    if ( !isset( $_POST['wp_google_my_business_auto_publish_meta_box_nonce'] ) || !wp_verify_nonce( $_POST['wp_google_my_business_auto_publish_meta_box_nonce'], basename( __FILE__ ) ) ){
	    return;
    }
    //don't do anything for autosaves 
    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ){
		return;
	}
    //check if user has permission to edit posts otherwise don't do anything 
    if ( ! current_user_can( 'edit_post', $post_id ) ){
		return;
	}
    
    //get and set options
    if ( isset( $_REQUEST['custom-google-share-message'] ) ) {
		update_post_meta( $post_id, '_custom_google_share_message', sanitize_text_field( $_POST['custom-google-share-message'] ) );
	}
    
    
    if ( isset( $_REQUEST['custom-google-button'] ) ) {
		update_post_meta( $post_id, '_custom_google_button', sanitize_text_field( $_POST['custom-google-button'] ) );
	}
    
    if ( isset( $_REQUEST['dont-share-post-google'] ) ) {
		update_post_meta( $post_id, '_dont_share_post_google', sanitize_text_field( $_POST['dont-share-post-google'] ) );
	} else {
        delete_post_meta($post_id, '_dont_share_post_google');
    }
    
    if ( isset( $_REQUEST['make-an-event'] ) ) {
		update_post_meta( $post_id, '_make_an_event', sanitize_text_field( $_POST['make-an-event'] ) );
	} else {
        delete_post_meta($post_id, '_make_an_event');
    }
    
    if ( isset( $_REQUEST['event-title'] ) ) {
		update_post_meta( $post_id, '_event_title', sanitize_text_field( $_POST['event-title'] ) );
	}
    
    if ( isset( $_REQUEST['event-start-date-time'] ) ) {
		update_post_meta( $post_id, '_event_start_date_time', sanitize_text_field( $_POST['event-start-date-time'] ) );
	}
    
    if ( isset( $_REQUEST['event-end-date-time'] ) ) {
		update_post_meta( $post_id, '_event_end_date_time', sanitize_text_field( $_POST['event-end-date-time'] ) );
	}
    
    
    if ( isset( $_REQUEST['location-selection-google'] ) ) {
		update_post_meta( $post_id, '_location_selection_google', sanitize_text_field( $_POST['location-selection-google'] ) );
	}

}
add_action( 'save_post', 'wp_google_my_business_auto_publish_save_meta_boxes_data',10,2);
/**
* 
*
*
* function to save authentication details through authentication process in the plugin settings - this is used when first authenticating
*/
function wp_google_my_business_auto_publish_save_authentication_details() {
	
    if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'save_authentication_details' ) ) {
        wp_die();
    } else {

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die();
        }

        //get the authorisation code returned by google
        $code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';

        if ( $code === '' ) {
            echo 'ERROR: missing authorisation code';
            wp_die();
        }

        //exchange the code for tokens server side so the client secret and tokens never touch the browser
        $response = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
            'body' => array(
                'code'          => $code,
                'client_id'     => WP_GOOGLE_MY_BUSINESS_AUTO_PUBLISH_CLIENT_ID,
                'client_secret' => WP_GOOGLE_MY_BUSINESS_AUTO_PUBLISH_CLIENT_SECRET,
                'redirect_uri'  => WP_GOOGLE_MY_BUSINESS_AUTO_PUBLISH_REDIRECT_URI,
                'grant_type'    => 'authorization_code',
            ),
        ));

        if ( is_wp_error( $response ) ) {
            echo 'ERROR: ' . esc_html( $response->get_error_message() );
            wp_die();
        }

        $jsondata = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 != wp_remote_retrieve_response_code( $response ) || empty( $jsondata['access_token'] ) ) {
            $errorMessage = isset( $jsondata['error_description'] ) ? $jsondata['error_description'] : ( isset( $jsondata['error'] ) ? $jsondata['error'] : 'token exchange failed' );
            echo 'ERROR: ' . esc_html( $errorMessage );
            wp_die();
        }

        $accessToken = sanitize_text_field( $jsondata['access_token'] );

        //google only returns a refresh token on consent, so keep the existing one if a new one isn't supplied
        $existingSettings = get_option( 'wp_google_my_business_auto_publish_auth_settings' );
        if ( ! empty( $jsondata['refresh_token'] ) ) {
            $refreshToken = sanitize_text_field( $jsondata['refresh_token'] );
        } elseif ( is_array( $existingSettings ) && ! empty( $existingSettings['refresh_token'] ) ) {
            $refreshToken = $existingSettings['refresh_token'];
        } else {
            $refreshToken = '';
        }


        //lets create an array which will store our updated settings
        $pluginSettings = array();

        //lets add our fields to the array
        $pluginSettings['access_token'] = $accessToken;
        $pluginSettings['refresh_token'] = $refreshToken;

        //update the options
        update_option('wp_google_my_business_auto_publish_auth_settings', $pluginSettings);

        //set the transient
        set_transient( 'wp_google_my_business_auto_publish_auth_settings',$accessToken,MINUTE_IN_SECONDS*45);

        //delete the transients when reauthenticating in case people added new locations or accounts
        delete_transient('wp_google_my_business_auto_publish_accounts');
        delete_transient('wp_google_my_business_auto_publish_locations');
        delete_transient('wp_google_my_business_auto_publish_location_images');

        echo 'SUCCESS';

        wp_die();
    }
   
}
add_action( 'wp_ajax_save_authentication_details', 'wp_google_my_business_auto_publish_save_authentication_details' );
/**
* 
*
*
* function to get access token when transient expires
*/
function wp_google_my_business_auto_publish_get_access_token() {
    
    $getTransient = get_transient('wp_google_my_business_auto_publish_auth_settings');
    
    //if the transient exists
    if ($getTransient != false){
        
        return $getTransient;

    } else {

        
        //the transient doesn't exist therefore do api call

        if( get_option('wp_google_my_business_auto_publish_auth_settings') ){

            $pluginSettings = get_option('wp_google_my_business_auto_publish_auth_settings');

            //current refresh token
            $currentRefreshToken = isset( $pluginSettings['refresh_token'] ) ? $pluginSettings['refresh_token'] : '';

            if ( empty( $currentRefreshToken ) ) {
                wp_google_my_business_auto_publish_api_error( 'access token refresh', __( 'No refresh token is stored.', 'wp-google-my-business-auto-publish' ) );
                return 'ERROR';
            }

            //do response - credentials go in the POST body rather than the URL so they don't end up in logs
            $response = wp_remote_post( 'https://oauth2.googleapis.com/token', array(
                'body' => array(
                    'refresh_token' => $currentRefreshToken,
                    'client_id'     => WP_GOOGLE_MY_BUSINESS_AUTO_PUBLISH_CLIENT_ID,
                    'client_secret' => WP_GOOGLE_MY_BUSINESS_AUTO_PUBLISH_CLIENT_SECRET,
                    'grant_type'    => 'refresh_token',
                ),
            ));

            if ( ! is_wp_error( $response ) ) {
                // The request went through successfully, check the response code against
                // what we're expecting
                if ( 200 == wp_remote_retrieve_response_code( $response ) ) {


                    //get new acess token and refresh token
                        
                    $jsondata = json_decode(preg_replace('/("\w+"):(\d+(\.\d+)?)/', '\\1:"\\2"', $response['body']), true); 

                    $newAccessToken = sanitize_text_field($jsondata['access_token']);
                    //$newRefreshToken = $jsondata['refresh_token'];

                    //now we need to update the settings
                    //set the new values from the existing array
                    $pluginSettings['access_token'] = $newAccessToken;
                    //$pluginSettings['refresh_token'] = $newRefreshToken;

                    //update the option
                    update_option('wp_google_my_business_auto_publish_auth_settings', $pluginSettings);
                    
                    //set the transient
                    //we will make this transient expire just before 60 minutes
                    set_transient( 'wp_google_my_business_auto_publish_auth_settings',$newAccessToken,MINUTE_IN_SECONDS*45);
                    
                    //return the array
                    return $newAccessToken;

                } else {
                    
                    //e.g. invalid_grant when the user has revoked access or the refresh token has expired
                    wp_google_my_business_auto_publish_api_error( 'access token refresh', wp_google_my_business_auto_publish_format_api_error( $response ) );
                    return 'ERROR';
                    
                }
            } else {
                wp_google_my_business_auto_publish_api_error( 'access token refresh', wp_google_my_business_auto_publish_format_api_error( $response ) );
                return 'ERROR';
            } 

        }
    
    }

    //never authenticated
    return 'ERROR';
    
}
/**
* 
*
*
* Function share post on google
*/
function wp_google_my_business_auto_publish_send_to_google($new_status, $old_status, $post) {

    //if the old status isn't published and the new statusis carry out the share to google
    if ('publish' === $new_status) {
        
        //get options
        $options = get_option( 'wp_google_my_business_auto_publish_settings' );

        //get categories user has chosen not to share and separate comma values and turn it into an array
        $explodedCategories = explode(",",$options['wp_google_my_business_auto_publish_dont_share_categories']);

        //get the current category
        $thePostCategory = get_the_category($post->ID);
        $thePostCategoryArray = array();

        foreach($thePostCategory as $categoryName){
            array_push($thePostCategoryArray,$categoryName->name);       
        }

        //compare the 2 arrays and count how many duplicates there are 
        $thePostCategoryComparison = count(array_intersect($explodedCategories,$thePostCategoryArray));    

        //get the custom post types the user has nominated to share    
        $explodedPostTypes = explode(",",$options['wp_google_my_business_auto_publish_dont_share_types']);
        $explodedPostTypes = array_map('strtolower', $explodedPostTypes);
        $postType = $post->post_type;

        //first check if the user has decided to not share the post and check if the user has nominated to not share category belonging to the post and then check if the user has nominated to share the post type whether this be a post, page or custom post type
        if(get_post_meta($post->ID, '_dont_share_post_google', true ) !== "yes" && $thePostCategoryComparison == 0 && in_array($postType,$explodedPostTypes)) {    

            //call share function here
            wp_google_my_business_auto_publish_send_to_google_common($post->ID);
   

        } //end if user has decided to share post
    } //end if post transition has gone to published
}
add_action( 'transition_post_status', 'wp_google_my_business_auto_publish_send_to_google', 10, 3 );
/**
* 
*
*
* common function which actually does the api call to google
*/
function wp_google_my_business_auto_publish_send_to_google_common($postID){

    //get options
    $options = get_option( 'wp_google_my_business_auto_publish_settings' );
    
    //create an associative array to be used for shortcode replacement    
    $variables = array(
        "post_title" => html_entity_decode(get_the_title($postID)),
        "post_excerpt" => get_the_excerpt($postID),
        "post_content" => preg_replace("~(?:\[/?)[^/\]]+/?\]~s", '',strip_tags(get_post_field('post_content',$postID))),
        "post_author" => get_the_author_meta('display_name',get_post_field('post_author',$postID)),
        "website_title" => html_entity_decode(get_bloginfo('name'))
    );    

    //if the custom comment has been blanked out try getting the default message otherwise get the custom comment
    if(strlen(get_post_meta($postID, '_custom_google_share_message', true ))<1) {
        $googleComment = $options['wp_google_my_business_auto_publish_default_share_message'];   
    } else {
        $googleComment = get_post_meta($postID, '_custom_google_share_message', true ); 
    }

    //for each variable used replace it with the actual value  
    foreach($variables as $key => $value){
        $googleComment = str_replace('['.strtoupper($key).']', $value, $googleComment); 
    }
    //limit the comment to 1500 characters total without splitting a multibyte UTF-8 character
    $googleComment = wp_google_my_business_auto_publish_truncate($googleComment, 1499);


    //have fallback option for custom button
    if(strlen(get_post_meta($postID, '_custom_google_button', true )) > 1) {
        $actionType = get_post_meta($postID, '_custom_google_button', true );
    } elseif(isset($options['wp_google_my_business_auto_publish_default_action_type'])) {
        $actionType = $options['wp_google_my_business_auto_publish_default_action_type'];     
    } else {
        $actionType = 'LEARN_MORE';
    }
    
    $eventEnabled = get_post_meta($postID, '_make_an_event', true );

    if($eventEnabled !== "yes"){
        //its a standard post
        $topicType = 'STANDARD';
    } else {
        $topicType = 'EVENT';    
    }
    
    //do actual API call
    // Create JSON body
    $json = array(
        'topicType' => $topicType,
        'callToAction' => array(
            'url' => get_permalink($postID),
            'actionType' => $actionType
        ),
        'languageCode' => get_locale(),
        'summary' => $googleComment,
    );


    //check to see if there's a post thumbnail
    if(has_post_thumbnail($postID)){

        if(get_the_post_thumbnail_url($postID, 'full') !== false){
            $thumbnailUrl = get_the_post_thumbnail_url($postID, 'full');
        } else {
            $thumbnailUrl = get_the_post_thumbnail_url($postID);
        } 

        if($thumbnailUrl !== false){

            //do additional check for dimensions
            $imageInfo = getimagesize($thumbnailUrl);

            if($imageInfo == false){
                $imageInfo = array(
                    251,
                    251
                );
            }

            //get file size
            $headers = get_headers($thumbnailUrl, true);
            
            if ( isset($headers['Content-Length']) ) {
                $imageSize = intval($headers['Content-Length']);
            } else {
                $imageSize = 10241;
            }

            if( $imageInfo[0] > 250 && $imageInfo[1] > 250 && $imageSize > 10240 ){
                $json['media'] = array(
                    'sourceUrl' => $thumbnailUrl,
                    'mediaFormat' => 'PHOTO',
                ); 
            }
        }
    }
    
    //check to see if event
    if($eventEnabled == "yes"){
        
        $eventTitle = get_post_meta($postID, '_event_title', true );
        $eventStart = get_post_meta($postID, '_event_start_date_time', true );
        $eventEnd = get_post_meta($postID, '_event_end_date_time', true );
        
        
        $startDate = strtotime($eventStart);
        $endDate = strtotime($eventEnd);
        
        $startDateYear = date('Y',$startDate);
        $endDateYear = date('Y',$endDate);
        
        $startDateMonth = date('n',$startDate);
        $endDateMonth = date('n',$endDate);
        
        $startDateDay = date('j',$startDate);
        $endDateDay = date('j',$endDate);
        
        $startDateHours = date('G',$startDate);
        $endDateHours = date('G',$endDate);
        
        $startDateMinutes = intval(date('i',$startDate));
        $endDateMinutes = intval(date('i',$endDate));
        
        
        $json['event'] = array('title'=>$eventTitle,'schedule'=> array('startDate'=>array('year'=>$startDateYear,'month'=>$startDateMonth,'day'=>$startDateDay), 'startTime'=>array('hours'=>$startDateHours,'minutes'=>$startDateMinutes),'endDate'=>array('year'=>$endDateYear,'month'=>$endDateMonth,'day'=>$endDateDay), 'endTime'=>array('hours'=>$endDateHours,'minutes'=>$endDateMinutes)));   
 
    }
        
    //encode the array and stop before the HTTP request if the payload can't be encoded
    $json = wp_google_my_business_auto_publish_json_encode($json);

    if ( false === $json ) {
        return wp_google_my_business_auto_publish_record_share_result( $postID, array( __( 'Invalid UTF-8 data in the Google Business Profile message.', 'wp-google-my-business-auto-publish' ) ) );
    }
    
    //get locations we need to share to
    if(metadata_exists('post', $postID, '_location_selection_google')){
        $locationsToShareTo = get_post_meta($postID, '_location_selection_google', true ); 
    } else {
        $locationsToShareTo = $options['wp_google_my_business_auto_publish_default_locations'];
    }

    $locationsToShareToAsArray = explode(",",$locationsToShareTo);
    
    //if the array is empty return back the number
    //$countOfItemsInArray = count($locationsToShareToAsArray)-1;
    //return $countOfItemsInArray.' '.$locationsToShareTo;

    if(strlen($locationsToShareTo)<1){
        return "no profile";
    }

    //make sure we can authenticate before trying each location
    $accessToken = wp_google_my_business_auto_publish_get_access_token();

    if ( $accessToken === 'ERROR' ) {
        return wp_google_my_business_auto_publish_record_share_result( $postID, array( wp_google_my_business_auto_publish_not_connected_message() ) );
    }

    //used to get location name
    $locationData = wp_google_my_business_auto_publish_get_specific_location();
    
    //create an array which will hold any error messages, one per failed location
    $errorMessages = array();
    
    //loop through locations
    foreach($locationsToShareToAsArray as $location){

        $location = trim( $location );

        if ( $location === '' ) {
            continue;
        }

        $locationName = isset( $locationData[$location] ) ? $locationData[$location] : $location;

        $response = wp_remote_post( 'https://mybusiness.googleapis.com/v4/'.$location.'/localPosts', array(
            'headers' => array(
                'Authorization' => 'Bearer '.$accessToken,
                'Content-Type' => 'application/json; charset=utf-8',
            ),
            'body' => $json,
        ));    

        $status = wp_remote_retrieve_response_code($response);

        //only save to log if successful
        if ( ! is_wp_error( $response ) && 200 == $status ) {

            //save the response to a new meta option 
            //get and decode the response    
            $decodedBody = json_decode(preg_replace('/("\w+"):(\d+(\.\d+)?)/', '\\1:"\\2"', $response['body']), true); 

            //get current date and time in the wordpress format and to the wordpress timezone    
            $dateTime = date(get_option('date_format').' '.get_option('time_format'),strtotime(get_option('gmt_offset').' hours'));    

            $sharedUrl = isset( $decodedBody['searchUrl'] ) ? esc_url_raw( $decodedBody['searchUrl'] ) : '';

            //get the current time and create a link that goes to the post    
            $googleResponse = '<a target="_blank" href="'.esc_url($sharedUrl).'">'.esc_html($dateTime.' ('.$locationName.')').'</a>';   

            //update the post meta with time and URL        
            //if the post hasn't been shared before send an array with the data if it has been shared get the existing array and append the new item to the array
            if(metadata_exists('post',$postID,'_sent_to_google')){

                $existingShares = array();
                foreach(get_post_meta($postID, '_sent_to_google', true ) as $share){
                    array_push($existingShares,$share); 
                }
                array_push($existingShares,$googleResponse);
                update_post_meta($postID, '_sent_to_google',$existingShares);

            } else {
                update_post_meta($postID, '_sent_to_google',array($googleResponse));     
            }   

            //add the post meta which prevents the post being shared again
            update_post_meta($postID, '_dont_share_post_google','yes');

        } else {
            //keep every failure, prefixed with the location so multi location errors make sense
            $errorMessages[] = $locationName . ': ' . wp_google_my_business_auto_publish_api_error( 'share post ' . $postID, wp_google_my_business_auto_publish_format_api_error( $response ) );
        }

    } //end for each location

    return wp_google_my_business_auto_publish_record_share_result( $postID, $errorMessages );
    
}
/**
* 
*
*
* Save (or clear) the last share error on a post so failures from automatic publishing aren't silent,
* and return the value expected by callers: 'success' or the error message(s)
*/
function wp_google_my_business_auto_publish_record_share_result( $postID, $errorMessages ) {

    if ( empty( $errorMessages ) ) {
        delete_post_meta( $postID, '_google_share_error' );
        return 'success';
    }

    $message = implode( ' | ', $errorMessages );

    update_post_meta( $postID, '_google_share_error', array(
        'message' => $message,
        'time'    => current_time( 'timestamp' ),
    ));

    return $message;
}
/**
* 
*
*
* Share history entries are stored as links, only allow the link markup through when outputting them
*/
function wp_google_my_business_auto_publish_kses_share_history( $share ) {
    return wp_kses( (string) $share, array( 'a' => array( 'href' => array(), 'target' => array() ) ) );
}
/**
* 
*
*
* Output the last share error for a post (used on the post edit screen and posts list)
*/
function wp_google_my_business_auto_publish_render_share_error( $postID ) {

    $shareError = get_post_meta( $postID, '_google_share_error', true );

    if ( ! is_array( $shareError ) || empty( $shareError['message'] ) ) {
        return '';
    }

    $when = ! empty( $shareError['time'] ) ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $shareError['time'] ) : '';

    return '<span class="google-share-error" style="color: #d63638; display: block;">' . esc_html( sprintf( __( 'Last share failed %1$s: %2$s', 'wp-google-my-business-auto-publish' ), $when, $shareError['message'] ) ) . '</span>';
}
/**
* 
*
*
* This function shares a post to google by pressing the share to google button
*/
function wp_google_my_business_auto_publish_send_to_google_instantly(){

    $postID = intval($_POST['postID']);

    if ( ! wp_verify_nonce( $_POST['nonce'], 'post_to_google_'.$postID ) ) {
        wp_die(); 
    } else {
    
        if ( ! current_user_can( 'edit_post', $postID ) ){
            wp_die();
        }

        //call share method
        echo wp_google_my_business_auto_publish_send_to_google_common($postID);
        
        //return success
        //echo "success";
        wp_die(); // this is required to terminate immediately and return a proper response
    }
    
}
add_action( 'wp_ajax_post_to_google', 'wp_google_my_business_auto_publish_send_to_google_instantly' );
/**
* 
*
*
* This function updates the post meta when changed on the post
*/
function wp_google_my_business_auto_publish_update_meta_on_post(){
    
    if ( ! wp_verify_nonce( $_POST['nonce'], 'update_google_post_meta' ) ) {
        wp_die(); 
    } else {

        $post = intval($_POST['postID']);
        
        if ( ! current_user_can( 'edit_post', $post ) ){
            wp_die();
        }
        
        $updatedShareMessage = sanitize_text_field($_POST['updatedShareMessage']);
        $updatedButton = sanitize_text_field($_POST['updatedButton']);
        $updatedDontShareAction = sanitize_text_field($_POST['updatedDontShareAction']);
        
        $makeAnEventAction = sanitize_text_field($_POST['makeAnEventAction']);
        $eventTitle = sanitize_text_field($_POST['eventTitle']);
        $eventStartDateTime = sanitize_text_field($_POST['eventStartDateTime']);
        $eventEndDateTime = sanitize_text_field($_POST['eventEndDateTime']);
        $locations = sanitize_text_field($_POST['locations']);

        update_post_meta($post, '_event_title',$eventTitle);
        update_post_meta($post, '_event_start_date_time',$eventStartDateTime);
        update_post_meta($post, '_event_end_date_time',$eventEndDateTime);
        update_post_meta($post, '_custom_google_share_message',$updatedShareMessage);
        update_post_meta($post, '_custom_google_button',$updatedButton);
        update_post_meta($post, '_location_selection_google',$locations);
        
        if($updatedDontShareAction == "update"){
            update_post_meta($post, '_dont_share_post_google','yes');     
        } else {
            delete_post_meta($post, '_dont_share_post_google');    
        }

        if($makeAnEventAction == "update"){
            update_post_meta($post, '_make_an_event','yes');     
        } else {
            delete_post_meta($post, '_make_an_event');    
        }
        
        echo "success";
        wp_die();
    }

}
add_action( 'wp_ajax_update_google_post_meta', 'wp_google_my_business_auto_publish_update_meta_on_post' );
/**
* 
*
*
* Function to prevent republishing post that has already been sent to Google by default
*/
function wp_google_my_business_auto_publish_dont_republish($post_id, $post){

    if ( ! current_user_can( 'edit_post', $post_id ) ){
		return;
	}
    
    //check to see if post is published
    if('publish' == $post->post_status) { 
        update_post_meta( $post_id, '_dont_share_post_google', 'yes');    
    }  
}
add_action( 'save_post', 'wp_google_my_business_auto_publish_dont_republish',11,2);
/**
* 
*
*
* This function makes the above function only run the first time
*/
function wp_google_my_business_auto_publish_remove_function_except_first_publish(){
  remove_action('save_post','wp_google_my_business_auto_publish_dont_republish',11,2);
}
add_action('publish_to_publish','wp_google_my_business_auto_publish_remove_function_except_first_publish');
/**
* 
*
*
* Check if it's necessary to add a column to the all pages listing
*/
function wp_google_my_business_auto_publish_page_column_required(){
    
    //get options
    $options = get_option( 'wp_google_my_business_auto_publish_settings' );

    if(get_option( 'wp_google_my_business_auto_publish_settings' )){

        $explodedPostTypes = explode(",",$options['wp_google_my_business_auto_publish_dont_share_types']);
        $explodedPostTypes = array_map('strtolower', $explodedPostTypes);
        if(in_array("page",$explodedPostTypes)){
            return true;    
        } else {
            return false;
        }
    } else {
        return false;
    }
}
/**
* 
*
*
* Create new column on the posts page
*/
function wp_google_my_business_auto_publish_additional_posts_column($columns) {
    
    $options = get_option( 'wp_google_my_business_auto_publish_settings' );
    
    if(isset($options['wp_google_my_business_auto_publish_hide_posts_column'])){
        return $columns;
    } else {
        $new_columns = array(
        'shared_on_google' => __( 'Shared on Google', 'wp-google-my-business-auto-publish' ),
        );
        $filtered_columns = array_merge( $columns, $new_columns );
        return $filtered_columns;       
    }
}
add_filter('manage_posts_columns', 'wp_google_my_business_auto_publish_additional_posts_column');
if(wp_google_my_business_auto_publish_page_column_required()==true){
    add_filter('manage_page_posts_columns', 'wp_google_my_business_auto_publish_additional_posts_column');   
}
/**
* 
*
*
* Add content to the new posts page column
*/
function wp_google_my_business_auto_publish_additional_posts_column_data( $column ) {
    
    $options = get_option( 'wp_google_my_business_auto_publish_settings' );
    
    // Get the post object for this row so we can output relevant data
    global $post;
  
    // Check to see if $column matches our custom column names
    switch ( $column ) {

    case 'shared_on_google' :
    if(metadata_exists('post', $post->ID, '_sent_to_google')) {
        foreach(array_reverse((array) get_post_meta($post->ID, '_sent_to_google', true )) as $share){
            echo wp_google_my_business_auto_publish_kses_share_history($share).'</br>';
        }   
    } else {
        echo 'Not shared <a class="send-to-google" data-nonce="'. wp_create_nonce( 'post_to_google_'.$post->ID ).'" href="" data="'.esc_attr($post->ID).'">Share now</a>';    
    } 

    //show the last share error (e.g. from automatic publishing) so failures aren't silent
    echo wp_google_my_business_auto_publish_render_share_error( $post->ID );
      break;    
    }
}
add_action( 'manage_posts_custom_column', 'wp_google_my_business_auto_publish_additional_posts_column_data' );
// if pages have been opted not to be shared hide the column on the all pages listing
if(wp_google_my_business_auto_publish_page_column_required()==true){
    add_action('manage_page_posts_custom_column', 'wp_google_my_business_auto_publish_additional_posts_column_data');
}
/**
* 
*
*
* function to do a manual post to google from the plugin settings 
*/
function wp_google_my_business_auto_publish_post_now_to_google() {
    
    //if not admin dont do anything
    if (!current_user_can('manage_options')) {
        wp_die();    
    }

    if ( ! wp_verify_nonce( $_POST['nonce'], 'post_now_to_google' ) ) {
        wp_die(); 
    } else {
    
        //get options
        $options = get_option( 'wp_google_my_business_auto_publish_settings' );
        
        //get the code field
        $postContent = stripslashes(sanitize_text_field($_POST['postContent']));
        $postLink = sanitize_text_field($_POST['postLink']);
        $postAction = sanitize_text_field($_POST['postAction']);
        $postImage = sanitize_text_field($_POST['postImage']);
        $eventEnable = sanitize_text_field($_POST['eventEnable']);
        $eventName = sanitize_text_field($_POST['eventName']);
        $eventStart = sanitize_text_field($_POST['eventStart']);
        $eventEnd = sanitize_text_field($_POST['eventEnd']);
        $locations = sanitize_text_field($_POST['locations']);
        $locationsArray = explode(",",$locations);

        
        if($eventEnable !== "true"){
            //its a standard post
            $topicType = 'STANDARD';
        } else {
            $topicType = 'EVENT';    
        }

        //do actual API call
        // Create JSON body
        $json = array(
            'topicType' => $topicType,
            'languageCode' => get_locale(),
            'summary' => $postContent,
        );
        
        //check if we need to add a link
        if(strlen($postLink) > 7 && $postLink !== 'https://'){
            $json['callToAction'] = array(
                'url' => $postLink,
                'actionType' => $postAction,
            );      
        }
        
        //check to see if there's a post thumbnail
        if( strlen($postImage) > 7 && strpos($postImage, 'http') !== false){

            //do additional check for dimensions
            $imageInfo = getimagesize($postImage);

            //get file size
            $headers = get_headers($postImage, true);
            
            if ( isset($headers['Content-Length']) ) {
                $imageSize = intval($headers['Content-Length']);
            } else {
                $imageSize = 10241;
            }

            if( $imageInfo[0] > 250 && $imageInfo[1] > 250 && $imageSize > 10240 ){
                $json['media'] = array(
                    'sourceUrl' => $postImage,
                    'mediaFormat' => 'PHOTO',
                ); 
            }


        }
        
        //check to see if event
        if($eventEnable == "true"){

            $startDate = strtotime($eventStart);
            $endDate = strtotime($eventEnd);
            
            $startDateYear = date('Y',$startDate);
            $endDateYear = date('Y',$endDate);
            
            $startDateMonth = date('n',$startDate);
            $endDateMonth = date('n',$endDate);
            
            $startDateDay = date('j',$startDate);
            $endDateDay = date('j',$endDate);
            
            $startDateHours = date('G',$startDate);
            $endDateHours = date('G',$endDate);
            
            $startDateMinutes = intval(date('i',$startDate));
            $endDateMinutes = intval(date('i',$endDate));
            
            
            $json['event'] = array('title'=>$eventName,'schedule'=> array('startDate'=>array('year'=>$startDateYear,'month'=>$startDateMonth,'day'=>$startDateDay), 'startTime'=>array('hours'=>$startDateHours,'minutes'=>$startDateMinutes),'endDate'=>array('year'=>$endDateYear,'month'=>$endDateMonth,'day'=>$endDateDay), 'endTime'=>array('hours'=>$endDateHours,'minutes'=>$endDateMinutes)));   

        }
            

        //encode the array and stop before the HTTP request if the payload can't be encoded
        $json = wp_google_my_business_auto_publish_json_encode($json);

        if ( false === $json ) {
            wp_send_json_error( array( 'message' => __( 'Invalid UTF-8 data in the Google Business Profile message.', 'wp-google-my-business-auto-publish' ) ) );
        }

        //make sure we can authenticate before trying each location
        $accessToken = wp_google_my_business_auto_publish_get_access_token();

        if ( $accessToken === 'ERROR' ) {
            wp_send_json_error( array( 'message' => wp_google_my_business_auto_publish_not_connected_message() ) );
        }
        
        $locationData = wp_google_my_business_auto_publish_get_specific_location();

        //successful posts (url and location name) and per location error messages
        $sharedPosts = array();
        $errorMessages = array();
        
        //loop through each account
        foreach($locationsArray as $location){

            $location = trim( $location );

            if ( $location === '' ) {
                continue;
            }

            $locationName = isset( $locationData[$location] ) ? $locationData[$location] : $location;
            
            $response = wp_remote_post( 'https://mybusiness.googleapis.com/v4/'.$location.'/localPosts', array(
                'headers' => array(
                    'Authorization' => 'Bearer '.$accessToken,
                    'Content-Type' => 'application/json; charset=utf-8',
                ),
                'body' => $json,
            ));    

            if ( ! is_wp_error( $response ) && 200 == wp_remote_retrieve_response_code($response) ) {

                $decodedBody = json_decode(preg_replace('/("\w+"):(\d+(\.\d+)?)/', '\\1:"\\2"', $response['body']), true); 

                $sharedPosts[] = array(
                    'url'  => isset( $decodedBody['searchUrl'] ) ? esc_url_raw( $decodedBody['searchUrl'] ) : '',
                    'name' => $locationName,
                );

            } else {
                $errorMessages[] = $locationName . ': ' . wp_google_my_business_auto_publish_api_error( 'post now', wp_google_my_business_auto_publish_format_api_error( $response ) );
            }
        
        } //end for each

        if ( empty( $sharedPosts ) && empty( $errorMessages ) ) {
            wp_send_json_error( array( 'message' => __( 'No location was selected.', 'wp-google-my-business-auto-publish' ) ) );
        }

        //report partial success as well, e.g. posted to one location but not another
        $result = array(
            'posts'  => $sharedPosts,
            'errors' => $errorMessages,
        );

        if ( empty( $sharedPosts ) ) {
            $result['message'] = implode( ' | ', $errorMessages );
            wp_send_json_error( $result );
        }

        wp_send_json_success( $result );

    }
}
add_action( 'wp_ajax_post_now_to_google', 'wp_google_my_business_auto_publish_post_now_to_google' );
/**
* 
*
*
* function to delete post on google
*/
function wp_google_my_business_auto_publish_delete_post() {
    
    if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'delete_post_on_google' ) ) {
        wp_die();
    } else {

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die();
        }

        //the post id is the full google resource name e.g. accounts/123/locations/456/localPosts/789
        //(previously this was run through intval which turned it into 0 and broke deleting)
        $postID = isset( $_POST['postID'] ) ? sanitize_text_field( wp_unslash( $_POST['postID'] ) ) : '';

        if ( ! preg_match( '#^accounts/[A-Za-z0-9_-]+/locations/[A-Za-z0-9_-]+/localPosts/[A-Za-z0-9_-]+$#', $postID ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid Google post ID.', 'wp-google-my-business-auto-publish' ) ) );
        }

        $accessToken = wp_google_my_business_auto_publish_get_access_token();

        if ( $accessToken === 'ERROR' ) {
            wp_send_json_error( array( 'message' => wp_google_my_business_auto_publish_not_connected_message() ) );
        }

        $response = wp_remote_request( 'https://mybusiness.googleapis.com/v4/'.$postID, array(
            'headers' => array(
                'Authorization' => 'Bearer '.$accessToken,
            ),
            'method' => 'DELETE',
        ));

        if ( ! is_wp_error( $response ) && 200 == wp_remote_retrieve_response_code($response) ) {
            wp_send_json_success();
        } else {
            wp_send_json_error( array( 'message' => wp_google_my_business_auto_publish_api_error( 'delete post', wp_google_my_business_auto_publish_format_api_error( $response ) ) ) );
        }
    }
    
}
add_action( 'wp_ajax_delete_post_on_google', 'wp_google_my_business_auto_publish_delete_post' );
/**
* 
*
*
* function to dismiss welcome message for current version
*/
function wp_google_my_business_auto_publish_dismiss_welcome_message() {
    
    if (!current_user_can('manage_options')) {
        wp_die();
    }

    if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'dismiss_welcome_message' ) ) {
        wp_die();
    }

	//get options
    $options = get_option( 'wp_google_my_business_auto_publish_settings' );

    $pluginVersion = sanitize_text_field($_POST['pluginVersion']);
    
    $options['wp_google_my_business_auto_publish_dismiss_welcome_message'] = $pluginVersion;
    
    //update the options
    update_option('wp_google_my_business_auto_publish_settings', $options);
    
    echo 'SUCCESS';
    wp_die();    
    
    
}
add_action( 'wp_ajax_dismiss_welcome_message', 'wp_google_my_business_auto_publish_dismiss_welcome_message' );
/**
* 
*
*
* function to get accounts array stored in transients
*/
function wp_google_my_business_auto_publish_get_accounts() {
    
    $transientName = 'wp_google_my_business_auto_publish_accounts';
    
    $getTransient = get_transient($transientName);
        
    //if the transient exists
    if ($getTransient != false){

        return $getTransient;

    } else {
        
        $url = 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts?pageSize=100';
        // $old_url = 'https://mybusiness.googleapis.com/v4/accounts';

        //there's no transient so do the api call
        $response = wp_remote_get( $url, array(
            'headers' => array(
                'Authorization' => 'Bearer '.wp_google_my_business_auto_publish_get_access_token(),
            ),
        ));

 
        if(200 == wp_remote_retrieve_response_code( $response )) {

            $jsondata = json_decode($response['body'],true); 

            //google omits the accounts key entirely when there are no accounts
            $accounts = ( is_array( $jsondata ) && ! empty( $jsondata['accounts'] ) ) ? $jsondata['accounts'] : array();

            //don't cache an empty result for 7 days, otherwise newly added accounts won't appear
            if ( ! empty( $accounts ) ) {
                set_transient($transientName,$accounts,DAY_IN_SECONDS*7);
            }

            return $accounts;

        } else {

            wp_google_my_business_auto_publish_api_error( 'get accounts', wp_google_my_business_auto_publish_format_api_error( $response ) );

            return 'ERROR';
            
        }
        
    }
    
}
/**
* 
*
*
* function to get locations array stored in transients
*/
function wp_google_my_business_auto_publish_get_locations() {
    
    $transientName = 'wp_google_my_business_auto_publish_locations';
    
    $getTransient = get_transient($transientName);
        
    //if the transient exists
    if ($getTransient != false){

        return $getTransient;

    } else {
        
        if( get_option('wp_google_my_business_auto_publish_settings') ){

            //there's no transient so do the api call
            $pluginSettings = get_option('wp_google_my_business_auto_publish_settings');
            $accountName = $pluginSettings['wp_google_my_business_auto_publish_account_selection'];
            
            $url = 'https://mybusinessbusinessinformation.googleapis.com/v1/'.$accountName.'/locations?readMask=storeCode,regularHours,name,languageCode,title,phoneNumbers,categories,storefrontAddress,websiteUri,regularHours,specialHours,serviceArea,labels,adWordsLocationExtensions,latlng,openInfo,metadata,profile,relationshipData,moreHours&pageSize=100'; //for some reason storefrontaddress doesn't work! Whish is what we need
            // $old_url = 'https://mybusiness.googleapis.com/v4/'.$accountName.'/locations';

            $response = wp_remote_get( $url, array(
                'headers' => array(
                    'Authorization' => 'Bearer '.wp_google_my_business_auto_publish_get_access_token(),
                ),
            ));
            
    
            if(200 == wp_remote_retrieve_response_code( $response )) {

                $jsondata = json_decode($response['body'],true); 

                //google omits the locations key entirely when there are no locations
                $locations = ( is_array( $jsondata ) && ! empty( $jsondata['locations'] ) ) ? $jsondata['locations'] : array();

                //don't cache an empty result for 7 days, otherwise newly added locations won't appear
                if ( ! empty( $locations ) ) {
                    set_transient($transientName,$locations,DAY_IN_SECONDS*7);
                }
                
                return $locations;

            } else {

                wp_google_my_business_auto_publish_api_error( 'get locations', wp_google_my_business_auto_publish_format_api_error( $response ) );
                
                return 'ERROR';
                
            }
        }
        
    }
    
}
/**
* 
*
*
* function to get locations as an associative array - good for getting the name of a specific location
*/
function wp_google_my_business_auto_publish_get_specific_location() {
    
    $getLocations = wp_google_my_business_auto_publish_get_locations();

    $pluginSettings = get_option('wp_google_my_business_auto_publish_settings');
    $accountName = ( is_array( $pluginSettings ) && isset( $pluginSettings['wp_google_my_business_auto_publish_account_selection'] ) ) ? $pluginSettings['wp_google_my_business_auto_publish_account_selection'] : '';

    //turn locations data into retrievable data via an associative array
    $locationData = array();

    if ( is_array( $getLocations ) ) {
        foreach($getLocations as $getLocation){

            if ( ! isset( $getLocation['name'] ) ) {
                continue;
            }

            $full_location_id = $accountName.'/'.$getLocation['name'];

            $locationData[$full_location_id] = isset( $getLocation['title'] ) ? $getLocation['title'] : $getLocation['name'];
        }
    }

    return $locationData;

}
/**
* 
*
*
* function to get location images, thanks Google for making this so difficult compared to API v3!
*/
function wp_google_my_business_auto_publish_get_location_images() {
    
    $transientName = 'wp_google_my_business_auto_publish_location_images';
    
    $getTransient = get_transient($transientName);
        
    //if the transient exists
    if ($getTransient != false){

        return $getTransient;

    } else {
        
        //there's no transient so do the api call
        
        $existingLocations = wp_google_my_business_auto_publish_get_locations();
        
        $locationImagesArray = array();
        
        
        if($existingLocations !== "ERROR"){
            foreach($existingLocations as $location){
                
                // $locationName = $location['name'];
                
                // //now lets get the profile image
                // $response = wp_remote_get('https://mybusiness.googleapis.com/v4/'.$locationName.'/media', array(
                //     'headers' => array(
                //         'Authorization' => 'Bearer '.wp_google_my_business_auto_publish_get_access_token(),
                //     ),
                // ));
                
                // if(200 == wp_remote_retrieve_response_code( $response )) {

                //     $jsondata = json_decode($response['body'],true); 

                //     if(array_key_exists('mediaItems',$jsondata)){
                //         $locationImages = $jsondata['mediaItems'];

                //         // var_dump($locationImages);
                        
                //         //now cycle through all the images
                //         foreach($locationImages as $locationImage){
                //             if($locationImage['locationAssociation']['category'] == 'PROFILE'){
                //                 $locationProfileImage = $locationImage['thumbnailUrl'];  
                //             }
                            
                //         } //end foreach
                        
                //         if(isset($locationProfileImage)){ 
                //             $locationImagesArray[$locationName] = $locationProfileImage;    
                //         }
                //     }
                    
                // } //end if success
                
            } //end foreach location
            
            //now lets save this array as a long lasting transient
            set_transient($transientName,$locationImagesArray,DAY_IN_SECONDS*365);
            return $locationImagesArray;
            
        } //end if error 
 
    } //end if transient exists
    
}
/**
* 
*
*
* function to delete transients
*/
function wp_google_my_business_auto_publish_delete_transients() {
    
    if (!current_user_can('manage_options')) {
        wp_die();    
    }

    $transientName = sanitize_text_field($_POST['transientName']);

    if ( ! wp_verify_nonce( $_POST['nonce'], $transientName ) ) {
        wp_die(); 
    } else {
        //delete the transient
        delete_transient($transientName);
        echo 'SUCCESS';
        wp_die();  
    }
    
}
add_action( 'wp_ajax_delete_transient', 'wp_google_my_business_auto_publish_delete_transients' );
/**
* 
*
*
* function to create common form (used for both creating and editing posts)
*/
function wp_google_my_business_auto_publish_create_edit_form($postContent, $postLink, $postAction, $postImage, $makeAnEvent, $eventName, $eventStart, $eventEnd) {
    
    $html = '';
    
    //post content
    $html .= '<p class="google-post-field">';
    $html .= '<label>'.__('Post Content', 'wp-google_business-auto_publish').'</label>';
    
    $html .= '<textarea maxlength="1500" style="width: 100%;" id="post-content" rows="6">'.esc_textarea($postContent).'</textarea>';
    
    $html .= '<span class="textarea-counter"><span class="counter-number">0</span>/1500</span>';
    
    $html .= '</p>';
    
    
    //post link
    $html .= '<p class="google-post-field">';
    $html .= '<label>'.__('Post Link', 'wp-google_business-auto_publish').'</label>';
    
    $html .= '<input type="text" id="post-link" value="'.esc_url($postLink).'">';
        
    $html .= '</p>';
    
    
    //post action
    $html .= '<p class="google-post-field">';
    $html .= '<label>'.__('Post Action', 'wp-google_business-auto_publish').'</label>';
    
    $html .= '<select id="post-action">';
    
        $values = array('LEARN_MORE' => 'Learn More','BOOK' => 'Book','ORDER' => 'Order','SHOP' => 'Shop','SIGN_UP' => 'Sign Up');
    
        foreach($values as $key=>$value){
            
            if($key == $postAction){
                $selected = 'selected="selected"';    
            } else {
                $selected = '';        
            }
            
            $html .= '<option value="'.$key.'" '.$selected.'>'.$value.'</option>';   
        }

    $html .= '</select>';
    $html .= '</p>';
        
        
    //post image
    $html .= '<p class="google-post-field">';
    $html .= '<label>'.__('Post Image', 'wp-google_business-auto_publish').'</label>';
    
    $html .= '<input type="text" id="post-image" value="'.esc_url($postImage).'"> <button type="button" name="upload-btn" id="upload-btn" class="button-secondary"><i class="fa fa-picture-o" aria-hidden="true"></i> '.__('Upload Image', 'wp-google_business-auto_publish').'</button>';
    
    if($postImage == ''){
        $postImageStyle = 'display: none;';
    } else {
        $postImageStyle = '';     
    }
    
    $html .= '<img id="imagePreview" style="'.$postImageStyle.' margin-top: 10px; object-fit: cover; border-radius: 4px !important;"  src="'.esc_url($postImage).'" class="avatar avatar-96 photo" height="96" width="96">';
        
    $html .= '</p>';    
                        
   
    //make an event
    $html .= '<p class="google-post-field">';
    $html .= '<label>'.__('Make an Event', 'wp-google_business-auto_publish').'</label>';
    
    if($makeAnEvent == "EVENT"){
        $checked = 'checked';  
    } else {
        $checked = '';     
    }
    
    $html .= '<input type="checkbox" class="event-enable" id="event-enable" value="1" '.$checked.'>';
        
    $html .= '</p>';         

                      
    //event name
    $html .= '<p class="google-post-field event-option">';
    $html .= '<label>'.__('Event Name', 'wp-google_business-auto_publish').'</label>';
    
    $html .= '<input type="text" id="event-name" value="'.esc_attr($eventName).'">';
        
    $html .= '</p>';
    
    //event start
    $html .= '<p class="google-post-field event-option">';
    $html .= '<label>'.__('Event Start Date/Time', 'wp-google_business-auto_publish').'</label>';
    
    $html .= '<input type="text" id="event-start" value="'.esc_attr($eventStart).'" class="date-time-input">';
        
    $html .= '</p>';
    
    //event end
    $html .= '<p class="google-post-field event-option">';
    $html .= '<label>'.__('Event End Date/Time', 'wp-google_business-auto_publish').'</label>';
    
    $html .= '<input type="text" id="event-end" value="'.esc_attr($eventEnd).'" class="date-time-input">';
        
    $html .= '</p>';

    return $html;
    
}
/**
* 
*
*
* function to return form via ajax for edit screen
*/
function wp_google_my_business_auto_publish_get_post_form() {
    
    if (!current_user_can('manage_options')) {
        wp_die();    
    }
    
    $postContent = sanitize_text_field($_POST['postContent']);
    $postLink = sanitize_text_field($_POST['postLink']);
    $postAction = sanitize_text_field($_POST['postAction']);
    $postImage = sanitize_text_field($_POST['postImage']);
    $makeAnEvent = sanitize_text_field($_POST['makeAnEvent']);
    $eventName = sanitize_text_field($_POST['eventName']);
    $eventStart = sanitize_text_field($_POST['eventStart']);
    $eventEnd = sanitize_text_field($_POST['eventEnd']);

    echo wp_google_my_business_auto_publish_create_edit_form($postContent, $postLink, $postAction, $postImage, $makeAnEvent, $eventName, $eventStart, $eventEnd);
    
    wp_die();    
    
}
add_action( 'wp_ajax_get_post_form', 'wp_google_my_business_auto_publish_get_post_form' );
/**
* 
*
*
* function to update the post via ajax
*/
function wp_google_my_business_auto_publish_update_google_post() {
    
    if ( ! wp_verify_nonce( $_POST['nonce'], $_POST['postID'] ) ) {
        wp_die(); 
    } else {

        if (!current_user_can('manage_options')) {
            wp_die();    
        }
        
        $postID = sanitize_text_field($_POST['postID']);
        $postContent = sanitize_text_field($_POST['postContent']);
        $postLink = sanitize_text_field($_POST['postLink']);
        $postAction = sanitize_text_field($_POST['postAction']);
        $originalPostImage = sanitize_text_field($_POST['originalPostImage']);
        $postImage = sanitize_text_field($_POST['postImage']);
        $eventEnable = sanitize_text_field($_POST['eventEnable']);
        $eventName = sanitize_text_field($_POST['eventName']);
        $eventStart = sanitize_text_field($_POST['eventStart']);
        $eventEnd = sanitize_text_field($_POST['eventEnd']);
        
        
        if($eventEnable !== "true"){
            //its a standard post
            $topicType = 'STANDARD';
        } else {
            $topicType = 'EVENT';    
        }
        
        
        //do actual API call
        // Create JSON body
        $json = array(
            'topicType' => $topicType,
            'languageCode' => get_locale(),
            'summary' => $postContent,
        );
        
        
        //check if we need to add a link
        if(strlen($postLink) > 7 && $postLink !== 'https://'){
            $json['callToAction'] = array(
                'url' => $postLink,
                'actionType' => $postAction,
            );      
        }
        

        //only include the image in the update mask if the image passes the checks below
        $imageUpdateMask = '';

        //check to see if there's a post thumbnail
        if( strlen($postImage) > 7 && strpos($postImage, 'http') !== false){

            //do additional check for dimensions
            $imageInfo = getimagesize($postImage);

            //get file size
            $headers = get_headers($postImage, true);
            
            if ( isset($headers['Content-Length']) ) {
                $imageSize = intval($headers['Content-Length']);
            } else {
                $imageSize = 10241;
            }


            if( $imageInfo[0] > 250 && $imageInfo[1] > 250 && $imageSize > 10240 ){
                $json['media'] = array(
                    'sourceUrl' => $postImage,
                    'mediaFormat' => 'PHOTO',
                ); 

                //if the original image is a good image lets put that into the update make
                if (strpos($originalPostImage, 'googleusercontent.com') !== false) {
                    
                    //get the image identifier
                    $lastSlashInString = strrpos($originalPostImage, "/")+1;
                    $imageIdentifier = substr($originalPostImage,$lastSlashInString);
                    
                    $imageUpdateMask = ',media.'.$imageIdentifier.'.mediaFormat,media.'.$imageIdentifier.'.googleUrl';
                    
                } else {
                    $imageUpdateMask = ',media.a.mediaFormat,media.a.googleUrl';    
                }
            }

                
        } else {
            $imageUpdateMask = '';     
        }
        
        //echo $imageUpdateMask;

        
        //check to see if event
        if($eventEnable == "true"){

            $startDate = strtotime($eventStart);
            $endDate = strtotime($eventEnd);
            
            $startDateYear = date('Y',$startDate);
            $endDateYear = date('Y',$endDate);
            
            $startDateMonth = date('n',$startDate);
            $endDateMonth = date('n',$endDate);
            
            $startDateDay = date('j',$startDate);
            $endDateDay = date('j',$endDate);
            
            $startDateHours = date('G',$startDate);
            $endDateHours = date('G',$endDate);
            
            $startDateMinutes = intval(date('i',$startDate));
            $endDateMinutes = intval(date('i',$endDate));
            
            
            $json['event'] = array('title'=>$eventName,'schedule'=> array('startDate'=>array('year'=>$startDateYear,'month'=>$startDateMonth,'day'=>$startDateDay), 'startTime'=>array('hours'=>$startDateHours,'minutes'=>$startDateMinutes),'endDate'=>array('year'=>$endDateYear,'month'=>$endDateMonth,'day'=>$endDateDay), 'endTime'=>array('hours'=>$endDateHours,'minutes'=>$endDateMinutes)));   

        }
            

        //encode the array and stop before the HTTP request if the payload can't be encoded
        $json = wp_google_my_business_auto_publish_json_encode($json);

        if ( false === $json ) {
            wp_send_json_error( array( 'message' => __( 'Invalid UTF-8 data in the Google Business Profile message.', 'wp-google-my-business-auto-publish' ) ) );
        }

        $accessToken = wp_google_my_business_auto_publish_get_access_token();

        if ( $accessToken === 'ERROR' ) {
            wp_send_json_error( array( 'message' => wp_google_my_business_auto_publish_not_connected_message() ) );
        }

        $response = wp_remote_request( 'https://mybusiness.googleapis.com/v4/'.$postID.'?updateMask=languageCode,summary,callToAction.actionType,callToAction.url,event.title,event.schedule.startDate.year,event.schedule.startDate.month,event.schedule.startDate.day,event.schedule.startTime.hours,event.schedule.startTime.minutes'.$imageUpdateMask, array(
            'headers' => array(
                'Authorization' => 'Bearer '.$accessToken,
                'Content-Type' => 'application/json; charset=utf-8',
            ),
            'method' => 'PATCH',
            'body' => $json,
        ));

        if ( ! is_wp_error( $response ) && 200 == wp_remote_retrieve_response_code($response) ) {
            wp_send_json_success();
        } else {
            wp_send_json_error( array( 'message' => wp_google_my_business_auto_publish_api_error( 'update post', wp_google_my_business_auto_publish_format_api_error( $response ) ) ) );
        }
    }

}
add_action( 'wp_ajax_update_google_post', 'wp_google_my_business_auto_publish_update_google_post' );
/**
* 
*
*
* function to render location list items with particular items selected
*/
function wp_google_my_business_auto_publish_render_location_list_items($selectedItems) {
    
    
    //start output
    $html = '';
    
    //get options and variables
    $options = get_option( 'wp_google_my_business_auto_publish_settings' );
    $enabledLocations = ( is_array( $options ) && isset( $options['wp_google_my_business_auto_publish_location_selection'] ) ) ? $options['wp_google_my_business_auto_publish_location_selection'] : '';
    //explode on an empty string returns array(''), so strip out empty values
    $enabledLocationsAsArray = array_filter( array_map( 'trim', explode( ",", $enabledLocations ) ) );

    if ( empty( $enabledLocationsAsArray ) ) {
        return $html;
    }

    if ( ! is_array( $selectedItems ) ) {
        $selectedItems = array();
    }

    $getLocationImages = wp_google_my_business_auto_publish_get_location_images();

    // print_r($getLocationImages);

    //turn locations data into retrievable data via an associative array
    $locationData = wp_google_my_business_auto_publish_get_specific_location();

    if ( ! is_array( $locationData ) ) {
        $locationData = array();
    }

    foreach($enabledLocationsAsArray as $location){

        $locationId = $location;

        //skip locations that no longer exist on the google account
        if ( ! isset( $locationData[$locationId] ) ) {
            continue;
        }

        $locationName = $locationData[$locationId];
        

        //check if list item is in setting
        if(in_array($locationId, $selectedItems) || in_array('SHOW ALL ITEMS', $selectedItems)){
            $listClass = 'selected';
            $iconClass = 'fa-check-circle-o';
        } else {
            $listClass = ''; 
            $iconClass = 'fa-times-circle-o';
        }

        $html .= '<li title="'.esc_attr($locationName).'" class="location-list-item-small '.$listClass.'" data="'.esc_attr($locationId).'">';


            //image
            //only do image if image exists
            if(is_array($getLocationImages)){
                if(array_key_exists($locationId,$getLocationImages)){
                    $locationImage = $getLocationImages[$locationId]; 
                    $html .= '<img src="'.esc_url($locationImage).'" class="location-image" height="20" width="20">';
                }
            }
            

            //location information
            $html .= '<div class="location-information">';

                //name
                $html .= '<span class="location-name">'.esc_html($locationName).'</span>';

            $html .= '</div>';

            //render appropriate icon
            $html .= '<i class="location-selected-icon fa '.esc_attr($iconClass).'" aria-hidden="true"></i>';


        $html .= '</li>';
        
    }
    
    return $html;
}
/**
* 
*
*
* function to get reviews for a particular location
*/
function wp_google_my_business_auto_publish_get_reviews($location) {

    if($location == ''){
        return 'ERROR';
    }

    //parse location
    $locationParsed = explode('/',$location);
    $justLocation = $locationParsed[3];

    $transientName = 'reviews_'.$justLocation;
    
    $getTransient = get_transient($transientName);
        
    //if the transient exists
    if ($getTransient != false){

        return $getTransient;

    } else {
        
        //there's no transient so do the api call
        $pluginSettings = get_option('wp_google_my_business_auto_publish_settings');
        $accountName = $pluginSettings['wp_google_my_business_auto_publish_account_selection'];
        
        $response = wp_remote_get( 'https://mybusiness.googleapis.com/v4/'.$location.'/reviews?pageSize=200', array(
            'headers' => array(
                'Authorization' => 'Bearer '.wp_google_my_business_auto_publish_get_access_token(),
            ),
        ));
        
 
        if(200 == wp_remote_retrieve_response_code( $response )) {

            $jsondata = json_decode($response['body'],true); 

            if(is_array($jsondata) && array_key_exists('reviews',$jsondata)){
                $reviews = $jsondata['reviews'];
            } else {
                $reviews = array();    
            }

            set_transient($transientName,$reviews,DAY_IN_SECONDS*1);
            
            return $reviews;

        } else {

            //logged only, the reviews shortcode is public so the message isn't shown on the front end
            wp_google_my_business_auto_publish_api_error( 'get reviews', wp_google_my_business_auto_publish_format_api_error( $response ) );
            
            return 'ERROR';
            
        }
        
    }



}
/**
* 
*
*
* This function updates the shortcode preview
*/
function wp_google_my_business_auto_publish_update_shortcode(){
    
    if ( ! wp_verify_nonce( $_POST['nonce'], 'update_shortcode_preview' ) ) {
        wp_die(); 
    } else {

        if (!current_user_can('manage_options')) {
            wp_die();    
        }

        //set php variables from ajax variables
        $location = sanitize_text_field($_POST['location']);
        $type = sanitize_text_field($_POST['type']);
        $minimumStars = intval($_POST['minimumStars']);
        $sortBy = sanitize_text_field($_POST['sortBy']);
        $sortOrder = sanitize_text_field($_POST['sortOrder']);
        $reviewAmount = intval($_POST['reviewAmount']);
        $slidesPage = intval($_POST['slidesPage']);
        $slidesScroll = intval($_POST['slidesScroll']);
        $autoplay = sanitize_text_field($_POST['autoplay']);
        $speed = intval($_POST['speed']);
        $transition = sanitize_text_field($_POST['transition']);
        $readMore = sanitize_text_field($_POST['readMore']);
        $showStars = sanitize_text_field($_POST['showStars']);
        $showDate = sanitize_text_field($_POST['showDate']);
        $showQuotes = sanitize_text_field($_POST['showQuotes']);

        //return success
        echo wp_google_my_business_auto_publish_review_shortcode_content($location, $type, $minimumStars, $sortBy, $sortOrder, $reviewAmount, $slidesPage, $slidesScroll, $autoplay, $speed, $transition, $readMore, $showStars, $showDate, $showQuotes);

        wp_die(); // this is required to terminate immediately and return a proper response
    }
}
add_action( 'wp_ajax_update_shortcode_preview', 'wp_google_my_business_auto_publish_update_shortcode' );
/**
* 
*
*
* delete all plugin settings
*/
function wp_google_my_business_auto_publish_delete_all_plugin_settings() {

    if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'delete_gmb_settings' ) ) {
        wp_die();
    } else {

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die();
        }

        //delete options    
        delete_option('wp_google_my_business_auto_publish_auth_settings');
        delete_option('wp_google_my_business_auto_publish_settings');

        //delete transients
        delete_transient('wp_google_my_business_auto_publish_location_images');
        delete_transient('wp_google_my_business_auto_publish_accounts');
        delete_transient('wp_google_my_business_auto_publish_locations');
        delete_transient('wp_google_my_business_auto_publish_auth_settings');

        echo 'SUCCESS';

        wp_die(); 
    }    
}
add_action( 'wp_ajax_delete_gmb_settings', 'wp_google_my_business_auto_publish_delete_all_plugin_settings' );



?>