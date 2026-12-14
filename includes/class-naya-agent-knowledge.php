<?php
/**
 * Base de connaissances ecrite par l'agent Naya.
 *
 * L'agent apprend en travaillant : il decouvre qu'un produit est epuise, qu'une
 * question revient sans cesse, qu'une formulation convainc mieux. Cette classe
 * lui donne un carnet a lui pour le noter, sans jamais toucher a celui de
 * l'administrateur.
 *
 * Trois separations, volontaires :
 *
 *  1. DEUX CARNETS DISTINCTS. Le texte de l'administrateur vit dans
 *     naya_settings['knowledge'] ; celui de l'agent dans l'option
 *     naya_agent_knowledge. L'agent ne peut pas ecrire dans le premier, et une
 *     erreur de sa part ne detruit jamais le travail de l'humain.
 *  2. L'HUMAIN TRANCHE. Dans le prompt, le carnet de l'agent vient APRES celui
 *     de l'administrateur, et le modele recoit la consigne explicite de suivre
 *     l'administrateur en cas de contradiction.
 *  3. ANNULABLE. Chaque ecriture est horodatee, motivee et conservee (30
 *     versions). Une betise se repare en un clic depuis les reglages.
 *
 * Les garde-fous sont cote serveur, jamais cote agent : un modele de langage
 * se laisse convaincre, pas une validation PHP.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Naya_Agent_Knowledge {

	const OPTION     = 'naya_agent_knowledge';
	const HISTORIQUE = 'naya_agent_knowledge_history';
	const MAX_CHARS  = 8000;
	const MAX_VERSIONS = 30;

	/** Seul domaine vers lequel l'agent a le droit de pointer. */
	const DOMAINE_AUTORISE = 'https://feugjay.com';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_init', array( __CLASS__, 'declarer_option' ) );
	}

	/** L\'option vit dans le meme formulaire que les autres reglages. */
	public static function declarer_option() {
		register_setting( 'naya', self::OPTION, array(
			'type'              => 'string',
			'sanitize_callback' => array( __CLASS__, 'sanitize_admin' ),
			'default'           => '',
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Lecture                                                             */
	/* ------------------------------------------------------------------ */

	public static function texte() {
		return (string) get_option( self::OPTION, '' );
	}

	public static function historique() {
		$h = get_option( self::HISTORIQUE, array() );
		return is_array( $h ) ? $h : array();
	}

	/** L'agent a-t-il le droit d'ecrire ? Case a cocher des reglages. */
	public static function ecriture_autorisee() {
		$s = get_option( 'naya_settings', array() );
		// Absente des reglages (installation anterieure) = autorisee.
		return ! isset( $s['agent_write_enabled'] ) || ! empty( $s['agent_write_enabled'] );
	}

	/**
	 * Bloc injecte dans le prompt, apres celui de l'administrateur.
	 */
	public static function contexte() {
		$texte = trim( self::texte() );
		if ( '' === $texte ) {
			return '';
		}

		return "\n\n<connaissances_agent>\n"
			. "Notes que tu as toi-meme consignees au fil des conversations.\n"
			. "En cas de contradiction avec <connaissances_admin>, c'est TOUJOURS l'administrateur qui a raison : "
			. "ses informations priment sur les tiennes, sans exception.\n\n"
			. $texte
			. "\n</connaissances_agent>";
	}

	/* ------------------------------------------------------------------ */
	/* Routes                                                              */
	/* ------------------------------------------------------------------ */

	public static function routes() {
		register_rest_route( 'naya/v1', '/agent/knowledge', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'lire' ),
				'permission_callback' => array( 'Naya_Agent_API', 'can_read' ),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'ecrire' ),
				'permission_callback' => array( __CLASS__, 'can_write' ),
				'args'                => array(
					'content' => array( 'required' => true, 'type' => 'string' ),
					'reason'  => array( 'required' => true, 'type' => 'string' ),
				),
			),
		) );

		register_rest_route( 'naya/v1', '/agent/knowledge/restore', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'restaurer' ),
			'permission_callback' => array( __CLASS__, 'can_write' ),
			'args'                => array(
				'version' => array( 'required' => true, 'type' => 'integer' ),
			),
		) );
	}

	/**
	 * Ecriture : meme authentification que la lecture, plus l'autorisation
	 * explicite de l'administrateur.
	 */
	public static function can_write() {
		$lecture = Naya_Agent_API::can_read();
		if ( is_wp_error( $lecture ) || true !== $lecture ) {
			return $lecture;
		}

		if ( ! self::ecriture_autorisee() ) {
			return new WP_Error(
				'naya_agent_ecriture_desactivee',
				__( 'L\'ecriture par l\'agent est desactivee dans Reglages > Naya.', 'naya' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/** GET : les deux carnets et l'historique. */
	public static function lire() {
		$s = get_option( 'naya_settings', array() );

		return rest_ensure_response( array(
			'agent'       => array(
				'content'    => self::texte(),
				'length'     => strlen( self::texte() ),
				'max_length' => self::MAX_CHARS,
				'writable'   => self::ecriture_autorisee(),
			),
			// Lecture seule : l'agent doit savoir ce que dit l'administrateur
			// pour ne pas le contredire, mais ne peut pas y toucher.
			'admin'       => array(
				'content'   => isset( $s['knowledge'] ) ? (string) $s['knowledge'] : '',
				'read_only' => true,
				'note'      => __( 'Prioritaire sur les notes de l\'agent en cas de contradiction.', 'naya' ),
			),
			'history'     => self::historique(),
			'constraints' => array(
				'max_chars'       => self::MAX_CHARS,
				'plain_text_only' => true,
				'allowed_links'   => self::DOMAINE_AUTORISE,
				'no_contacts'     => true,
				'reason_required' => true,
			),
		) );
	}

	/** POST : remplace le carnet de l'agent. */
	public static function ecrire( WP_REST_Request $request ) {
		$contenu = (string) $request->get_param( 'content' );
		$raison  = trim( (string) $request->get_param( 'reason' ) );

		$verdict = self::valider( $contenu, $raison );
		if ( is_wp_error( $verdict ) ) {
			return $verdict;
		}

		self::enregistrer( trim( $contenu ), $raison );

		return rest_ensure_response( array(
			'ok'       => true,
			'content'  => self::texte(),
			'length'   => strlen( self::texte() ),
			'versions' => count( self::historique() ),
			'message'  => __( 'Notes enregistrees.', 'naya' ),
		) );
	}

	/** POST : revient a une version precedente. */
	public static function restaurer( WP_REST_Request $request ) {
		$version = (int) $request->get_param( 'version' );
		$h       = self::historique();

		$cible = null;
		foreach ( $h as $entree ) {
			if ( isset( $entree['version'] ) && (int) $entree['version'] === $version ) {
				$cible = $entree;
				break;
			}
		}

		if ( null === $cible ) {
			return new WP_Error(
				'naya_version_introuvable',
				sprintf(
					/* translators: %d: numero de version */
					__( 'Version %d introuvable dans l\'historique.', 'naya' ),
					$version
				),
				array( 'status' => 404 )
			);
		}

		self::enregistrer(
			(string) $cible['content'],
			sprintf(
				/* translators: %d: numero de version */
				__( 'Restauration de la version %d', 'naya' ),
				$version
			)
		);

		return rest_ensure_response( array(
			'ok'       => true,
			'restored' => $version,
			'content'  => self::texte(),
			'message'  => sprintf(
				/* translators: %d: numero de version */
				__( 'Version %d restauree.', 'naya' ),
				$version
			),
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Garde-fous                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Verifie le contenu propose. Chaque refus dit precisement ce qui cloche :
	 * un agent ne devine pas, il a besoin qu'on lui explique pour corriger.
	 *
	 * @return true|WP_Error
	 */
	public static function valider( $contenu, $raison ) {
		if ( '' === trim( (string) $raison ) ) {
			return new WP_Error(
				'naya_raison_requise',
				__( 'Le champ « reason » est obligatoire : expliquez en une phrase pourquoi vous modifiez les notes.', 'naya' ),
				array( 'status' => 400 )
			);
		}

		$contenu = (string) $contenu;
		$longueur = strlen( $contenu );
		if ( $longueur > self::MAX_CHARS ) {
			return new WP_Error(
				'naya_trop_long',
				sprintf(
					/* translators: 1: longueur proposee, 2: longueur maximale */
					__( 'Notes trop longues : %1$d caracteres pour un maximum de %2$d. Resumez ou supprimez ce qui ne sert plus.', 'naya' ),
					$longueur,
					self::MAX_CHARS
				),
				array( 'status' => 400 )
			);
		}

		// Texte brut uniquement : pas de balise, pas de script, pas de style.
		if ( $contenu !== wp_strip_all_tags( $contenu ) ) {
			return new WP_Error(
				'naya_html_interdit',
				__( 'Texte brut uniquement : retirez toutes les balises HTML.', 'naya' ),
				array( 'status' => 400 )
			);
		}

		// Liens : uniquement vers la boutique.
		if ( preg_match_all( '#\b(?:https?://|www\.)[^\s<>"\')]+#i', $contenu, $liens ) ) {
			foreach ( $liens[0] as $lien ) {
				if ( ! self::lien_autorise( $lien ) ) {
					return new WP_Error(
						'naya_lien_interdit',
						sprintf(
							/* translators: 1: lien refuse, 2: domaine autorise */
							__( 'Lien refuse : %1$s. Seuls les liens vers %2$s sont autorises.', 'naya' ),
							$lien,
							self::DOMAINE_AUTORISE
						),
						array( 'status' => 400 )
					);
				}
			}
		}

		// Coordonnees : elles n'ont rien a faire dans des notes generales.
		if ( preg_match( '/[\w.+-]+@[\w-]+\.[\w.-]+/u', $contenu, $m ) ) {
			return new WP_Error(
				'naya_email_interdit',
				sprintf(
					/* translators: %s: adresse detectee */
					__( 'Adresse e-mail interdite dans les notes (%s). Les coordonnees restent dans les conversations.', 'naya' ),
					$m[0]
				),
				array( 'status' => 400 )
			);
		}

		if ( preg_match( '/(?<!\d)(?:\+?\d[\d\s.\-]{6,}\d)(?!\d)/u', $contenu, $m ) ) {
			$chiffres = preg_replace( '/\D/', '', $m[0] );
			if ( strlen( $chiffres ) >= 7 ) {
				return new WP_Error(
					'naya_telephone_interdit',
					sprintf(
						/* translators: %s: suite de chiffres detectee */
						__( 'Numero de telephone interdit dans les notes (%s). Les coordonnees restent dans les conversations.', 'naya' ),
						trim( $m[0] )
					),
					array( 'status' => 400 )
				);
			}
		}

		return true;
	}

	/** Le lien pointe-t-il bien vers la boutique ? */
	private static function lien_autorise( $lien ) {
		$lien = rtrim( $lien, '.,;:!?' );
		$hote = wp_parse_url( 0 === stripos( $lien, 'www.' ) ? 'https://' . $lien : $lien, PHP_URL_HOST );
		if ( ! $hote ) {
			return false;
		}
		$hote     = strtolower( preg_replace( '/^www\./i', '', $hote ) );
		$attendu  = strtolower( preg_replace( '/^www\./i', '', (string) wp_parse_url( self::DOMAINE_AUTORISE, PHP_URL_HOST ) ) );
		$protocole = strtolower( (string) wp_parse_url( 0 === stripos( $lien, 'www.' ) ? 'https://' . $lien : $lien, PHP_URL_SCHEME ) );

		// Le sous-domaine est accepte, le domaine voisin ne l'est pas :
		// « feugjay.com.pirate.net » ne doit jamais passer.
		$meme_domaine = ( $hote === $attendu || substr( $hote, -strlen( '.' . $attendu ) ) === '.' . $attendu );

		return 'https' === $protocole && $meme_domaine;
	}

	/* ------------------------------------------------------------------ */
	/* Enregistrement                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Ecrit les notes, archive la version, et fait oublier aux caches ce
	 * qu'ils savaient : sans cela, Naya continuerait de repondre avec les
	 * anciennes notes pendant douze heures.
	 */
	public static function enregistrer( $contenu, $raison ) {
		$version = self::archiver( $contenu, $raison );
		update_option( self::OPTION, $contenu, false );
		return $version;
	}

	/**
	 * Archive une version et vide les caches, sans ecrire l'option elle-meme.
	 *
	 * Le formulaire des reglages passe par register_setting() : c'est
	 * WordPress qui ecrit l'option, et nous qui tenons l'historique. Sans
	 * cette separation, la valeur serait ecrite deux fois.
	 */
	public static function archiver( $contenu, $raison ) {
		$h = self::historique();

		$version = 1;
		foreach ( $h as $entree ) {
			if ( isset( $entree['version'] ) && (int) $entree['version'] >= $version ) {
				$version = (int) $entree['version'] + 1;
			}
		}

		array_unshift( $h, array(
			'version' => $version,
			'date'    => current_time( 'mysql' ),
			'reason'  => $raison,
			'content' => $contenu,
		) );

		update_option( self::HISTORIQUE, array_slice( $h, 0, self::MAX_VERSIONS ), false );
		self::purger();

		return $version;
	}

	/**
	 * Enregistrement depuis le formulaire des reglages.
	 *
	 * Passe par register_setting() et non par un hook sur naya_settings :
	 * si l\'administrateur ne corrige QUE ces notes, naya_settings ne change
	 * pas, son hook ne se declencherait pas, et la saisie serait perdue.
	 */
	public static function sanitize_admin( $valeur ) {
		$contenu = sanitize_textarea_field( (string) $valeur );
		$actuel  = self::texte();

		if ( $contenu === $actuel ) {
			return $actuel; // Rien n\'a change : pas de version inutile.
		}

		// Les garde-fous de longueur s\'appliquent aussi a l\'administrateur ;
		// le reste (liens, coordonnees) ne concerne que l\'agent.
		if ( strlen( $contenu ) > self::MAX_CHARS ) {
			add_settings_error(
				self::OPTION,
				'naya_trop_long',
				sprintf(
					/* translators: %d: longueur maximale */
					__( 'Notes de l\'agent non enregistrees : %d caracteres maximum.', 'naya' ),
					self::MAX_CHARS
				)
			);
			return $actuel;
		}

		self::archiver( $contenu, __( 'Modification par l\'administrateur', 'naya' ) );

		return $contenu;
	}

	/** Le contexte du prompt est mis en cache 12 h : il doit etre refait. */
	public static function purger() {
		if ( class_exists( 'Naya_Knowledge' ) ) {
			Naya_Knowledge::flush();
		} else {
			delete_transient( 'naya_knowledge' );
		}

		// LiteSpeed sert des pages entieres : une note changee doit s'y voir.
		if ( defined( 'LSCWP_V' ) || class_exists( 'LiteSpeed\Purge' ) ) {
			do_action( 'litespeed_purge_all' );
		}
	}
}
