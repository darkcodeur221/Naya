<?php
/**
 * API en lecture seule pour l'agent Naya (equipe d'agents Feugjay / OpenClaw).
 *
 * - Authentification : mot de passe d'application d'un administrateur, rien d'autre
 *   (pas de cookie : une page piegee ne peut pas l'appeler a la place de l'admin).
 * - Lecture seule : aucune route n'ecrit, ne supprime ni n'envoie de message.
 * - Donnees personnelles : numeros et e-mails masques. Les coordonnees completes
 *   restent dans l'admin Naya, visibles par Dark seulement.
 * - Toutes les requetes passent par $wpdb->prepare().
 */

defined( 'ABSPATH' ) || exit;

class Naya_Agent_API {

        const NS = 'naya/v1';

        public static function init() {
                add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
        }

        public static function routes() {
                register_rest_route( self::NS, '/agent/conversations', array(
                        'methods'             => 'GET',
                        'callback'            => array( __CLASS__, 'conversations' ),
                        'permission_callback' => array( __CLASS__, 'can_read' ),
                        'args'                => array(
                                'since'    => array( 'type' => 'string', 'default' => '' ),
                                'per_page' => array( 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ),
                                'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
                        ),
                ) );

                register_rest_route( self::NS, '/agent/conversations/(?P<id>\d+)', array(
                        'methods'             => 'GET',
                        'callback'            => array( __CLASS__, 'conversation' ),
                        'permission_callback' => array( __CLASS__, 'can_read' ),
                ) );

                register_rest_route( self::NS, '/agent/stats', array(
                        'methods'             => 'GET',
                        'callback'            => array( __CLASS__, 'stats' ),
                        'permission_callback' => array( __CLASS__, 'can_read' ),
                ) );
        }

        /** Administrateur authentifie par mot de passe d'application uniquement. */
        public static function can_read() {
                if ( ! did_action( 'application_password_did_authenticate' ) ) {
                        return new WP_Error( 'naya_agent_auth', __( 'Mot de passe d\'application requis.', 'naya' ), array( 'status' => 401 ) );
                }
                return current_user_can( 'manage_options' );
        }

        /** Masque numeros de telephone et e-mails : 77 123 45 67 -> 77 *** ** 67. */
        private static function masquer( $texte ) {
                if ( null === $texte || '' === $texte ) {
                        return $texte;
                }
                $texte = preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[e-mail]', $texte );
                return preg_replace_callback( '/(?:\+?221[\s.-]?)?(\d{2})[\s.-]?\d{3}[\s.-]?\d{2}[\s.-]?(\d{2})\b/', function ( $m ) {
                        return $m[1] . ' *** ** ' . $m[2];
                }, $texte );
        }

        public static function conversations( WP_REST_Request $request ) {
                global $wpdb;
                $per   = (int) $request['per_page'];
                $off   = ( (int) $request['page'] - 1 ) * $per;
                $ts    = $request['since'] ? strtotime( $request['since'] ) : false;
                $since = $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : '1970-01-01 00:00:00';

                $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT c.id, c.title, c.created_at, c.updated_at, c.notified_at, c.notify_reason, c.notify_priority,
                                (c.lead_contact IS NOT NULL AND c.lead_contact <> '') AS a_des_coordonnees,
                                c.rating, c.feedback,
                                (SELECT COUNT(*) FROM {$wpdb->prefix}naya_messages m WHERE m.conversation_id = c.id AND m.role = 'user') AS messages_visiteur
                         FROM {$wpdb->prefix}naya_conversations c
                         WHERE c.updated_at >= %s
                         ORDER BY c.updated_at DESC
                         LIMIT %d OFFSET %d",
                        $since, $per, $off
                ), ARRAY_A );

                foreach ( $rows as &$r ) {
                        $r['title']         = self::masquer( $r['title'] );
                        $r['notify_reason'] = self::masquer( $r['notify_reason'] );
                        $r['feedback']      = self::masquer( $r['feedback'] );
                }
                return rest_ensure_response( $rows );
        }

        public static function conversation( WP_REST_Request $request ) {
                global $wpdb;
                $id   = (int) $request['id'];
                $conv = $wpdb->get_row( $wpdb->prepare(
                        "SELECT id, title, created_at, updated_at, notified_at, notify_reason, notify_priority, rating, feedback
                         FROM {$wpdb->prefix}naya_conversations WHERE id = %d",
                        $id
                ), ARRAY_A );
                if ( ! $conv ) {
                        return new WP_Error( 'naya_not_found', __( 'Conversation introuvable.', 'naya' ), array( 'status' => 404 ) );
                }
                $msgs = $wpdb->get_results( $wpdb->prepare(
                        "SELECT role, content, created_at FROM {$wpdb->prefix}naya_messages
                         WHERE conversation_id = %d ORDER BY id ASC LIMIT 200",
                        $id
                ), ARRAY_A );
                foreach ( $msgs as &$m ) {
                        $m['content'] = self::masquer( $m['content'] );
                }
                $conv['title']         = self::masquer( $conv['title'] );
                $conv['notify_reason'] = self::masquer( $conv['notify_reason'] );
                $conv['feedback']      = self::masquer( $conv['feedback'] );
                $conv['messages']      = $msgs;
                return rest_ensure_response( $conv );
        }

        public static function stats() {
                $questions = array();
                foreach ( (array) Naya_Stats::top_questions() as $q ) {
                        $q = (array) $q;
                        foreach ( $q as $k => $v ) {
                                $q[ $k ] = is_string( $v ) ? self::masquer( $v ) : $v;
                        }
                        $questions[] = $q;
                }
                return rest_ensure_response( array(
                        'kpis'      => Naya_Stats::kpis(),
                        'questions' => $questions,
                ) );
        }
}
