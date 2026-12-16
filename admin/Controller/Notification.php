<?php
namespace HydraBooking\Admin\Controller;

if ( ! defined( 'ABSPATH' ) ) { exit; }


// Use Namespace
use HydraBooking\DB\Meta;
use HydraBooking\Admin\Controller\RouteController;
use HydraBooking\DB\Host;
class Notification {

	public function __construct() { 

	}
	public function create_endpoint() { 
		register_rest_route(
			'hydra-booking/v1',
			'/notifaction',
			array(
				'methods'  => 'GET',
				'callback' => array( $this, 'getNotification' ),
                'permission_callback' =>  array(new RouteController() , 'tfhb_manage_dashboard_permission'),
			)
		);

        register_rest_route(
			'hydra-booking/v1',
			'/notifaction/markasread',
			array(
				'methods'  => 'POST',
				'callback' => array( $this, 'MarkAsRead' ),
                'permission_callback' =>  array(new RouteController() , 'tfhb_manage_dashboard_permission'),
			)
		);
	}


	public function getNotification(){
        $current_user = wp_get_current_user();
		// get user role
		$current_user_role = ! empty( $current_user->roles[0] ) ? $current_user->roles[0] : '';
		$current_user_id   = $current_user->ID;
        $data_Query = [];
        if ( ! empty( $current_user_role ) && 'tfhb_host' == $current_user_role ) {
            $host = new Host();  
            $HostData = $host->getHostByUserId( $current_user_id );
			 $data_Query[] = array( 'object_id', '=', $HostData->id);
		}
        $data_Query[] = array( 'meta_key', '=', 'notification');
      
        $meta = new Meta();
        $notifications = $meta->get($data_Query, 10);
        // count total unread notification
        $total_unread = 0;

        foreach ($notifications as $key => $value) {
       
            $notifications[$key]->value = json_decode($value->value);

            // created_at is a TIMESTAMP read in the database session's clock; send it as ISO UTC
            // so the browser can tell how long ago it was
            $created_at = BookingTime::from_mysql_session( $value->created_at );
            if ( $created_at ) {
                $notifications[$key]->created_at = BookingTime::iso_utc( $created_at );
            }

            if($value->value->status == 'unread'){
                $total_unread++;
            }
        }

		$data = array(
			'status'     => true, 
			'notifications'     => $notifications, 
			'total_unread'     => $total_unread, 
		);

		return rest_ensure_response( $data );
	}

    // Add Notification
    public function AddNotification($data){ 
     
        $meta = new Meta();
 

        $value = array( 
            'booking_id' =>  $data->booking_id,
            'meeting_id' =>  $data->meeting_id, 
            'attendee_id' =>  $data->id,
            'attendee_name' =>  $data->attendee_name,
            'message' =>  __( 'Has booked a meeting', 'hydra-booking' ),
            'status' => 'unread', 
        );
        $data = array(
            'object_id' => $data->host_id,
            'object_type' => 'booking',
            'meta_key' =>  'notification', // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'value' => json_encode($value), 
        ); 

        $meta->add($data);
    }

    // Mark as Read
    // Only the notification IDs are taken from the request; everything else is read
    // from the database, so client-supplied keys never reach the SQL query.
    public function MarkAsRead( $request ){
        $body = $request->get_json_params();
        if ( ! is_array( $body ) ) {
            $body = json_decode( $request->get_body(), true );
        }

        $ids = array();
        if ( is_array( $body ) ) {
            foreach ( $body as $item ) {
                if ( is_array( $item ) && isset( $item['id'] ) && is_numeric( $item['id'] ) && (int) $item['id'] > 0 ) {
                    $ids[] = (int) $item['id'];
                }
            }
        }
        $ids = array_unique( $ids );

        // A host may only mark their own notifications as read.
        $host_id = null;
        $current_user = wp_get_current_user();
        if ( ! current_user_can( 'manage_options' ) && in_array( 'tfhb_host', (array) $current_user->roles, true ) ) {
            $host     = new Host();
            $HostData = $host->getHostByUserId( $current_user->ID );
            $host_id  = ! empty( $HostData->id ) ? (int) $HostData->id : 0;
        }

        $meta = new Meta();
        foreach ( $ids as $id ) {
            $rows = $meta->get(
                array(
                    array( 'id', '=', $id ),
                    array( 'meta_key', '=', 'notification' ),
                ),
                1
            );
            if ( empty( $rows ) ) {
                continue;
            }
            $row = $rows[0];

            if ( null !== $host_id && (int) $row->object_id !== $host_id ) {
                continue;
            }

            $value = json_decode( $row->value, true );
            if ( ! is_array( $value ) ) {
                $value = array();
            }
            $value['status'] = 'read';

            $meta->update(
                array(
                    'id'    => $id,
                    'value' => wp_json_encode( $value ),
                )
            );
        }

        $data = array(
            'status'     => true, 
            'message'     =>  __('Notification Marked as Read', 'hydra-booking'),
        );

        return rest_ensure_response( $data );
    }
    
}
