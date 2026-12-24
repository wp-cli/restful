<?php

namespace WP_REST_CLI;

use WP_CLI;
use WP_CLI\Configurator;
use WP_CLI\Context;
use WP_CLI\Utils;
use WP_REST_Request;
use WP_REST_Server;

class Runner {

	/**
	 * REST API `--context` value captured when WP-CLI's global `--context`
	 * parameter intercepts a local `--context=<context>` flag on a `wp rest`
	 * command.
	 *
	 * @var string|null
	 */
	private static $rest_context = null;

	/**
	 * Consume and return the REST API `--context` value captured from CLI arguments, if any.
	 *
	 * Clears the stored value so subsequent in-process commands (for example via
	 * `WP_CLI::runcommand()` with `launch => false`) do not inherit it.
	 *
	 * @return string|null
	 */
	public static function consume_rest_context() {
		$rest_context       = self::$rest_context;
		self::$rest_context = null;

		return $rest_context;
	}

	/**
	 * Pass local `--context=<context>` flags on `wp rest` commands through to the
	 * REST API instead of letting WP-CLI's global `--context` parameter reject them.
	 *
	 * In WP-CLI's default (non-strict) argument parsing mode, `--context=<value>`
	 * is always claimed as a global execution context (`cli`, `admin`, `frontend`,
	 * `auto`), even when placed after `wp rest ...`. When a non-WP-CLI context
	 * value (such as `embed`, `view`, or `edit`) is passed after the command name,
	 * capture it for the REST command and delegate WordPress loading to the global
	 * `--context` (or `auto` if none was specified before the command).
	 *
	 * Note: Because `Configurator::unmix_assoc_args()` collapses `--context` into a
	 * single scalar before dispatching alias-group child processes, a distinct global
	 * `--context` is not preserved on alias-group children when a local `--context`
	 * is also passed in non-strict mode; use `WP_CLI_STRICT_ARGS_MODE=1` in that case.
	 *
	 * @param array<string, \WP_CLI\Context> $contexts Registered WP-CLI contexts.
	 * @return array<string, \WP_CLI\Context>
	 */
	public static function filter_contexts( $contexts ) {
		if ( null !== self::$rest_context && array_key_exists( self::$rest_context, $contexts ) ) {
			return $contexts;
		}

		self::$rest_context = null;

		if ( getenv( 'WP_CLI_STRICT_ARGS_MODE' ) ) {
			return $contexts;
		}

		$runner    = WP_CLI::get_runner();
		$arguments = $runner->arguments;
		if ( empty( $arguments ) || 'rest' !== $arguments[0] ) {
			return $contexts;
		}

		$argv     = isset( $GLOBALS['argv'] ) && is_array( $GLOBALS['argv'] ) ? $GLOBALS['argv'] : array();
		$cli_args = array();
		foreach ( array_slice( $argv, 1 ) as $arg ) {
			if ( is_string( $arg ) ) {
				$cli_args[] = $arg;
			}
		}

		list( $global_context, $local_context ) = self::extract_cli_contexts( $cli_args );

		if ( null === $local_context || array_key_exists( $local_context, $contexts ) ) {
			return $contexts;
		}

		$fallback_context = null !== $global_context
			? $global_context
			: ( array_key_exists( Context::AUTO, $contexts ) ? Context::AUTO : Context::CLI );

		if ( $fallback_context === $local_context ) {
			return $contexts;
		}

		self::$rest_context = $local_context;

		$contexts[ $local_context ] = new class( $fallback_context ) implements Context {
			/** @var string */
			private $fallback_context;

			/**
			 * @param string $fallback_context
			 */
			public function __construct( $fallback_context ) {
				$this->fallback_context = $fallback_context;
			}

			/**
			 * @param array<string, mixed> $config
			 * @return void
			 */
			public function process( $config ) {
				$config['context'] = $this->fallback_context;
				WP_CLI::get_runner()->context_manager->switch_context( $config );
			}
		};

		return $contexts;
	}

	/**
	 * Extract global (before command) and local (after command) `--context` values
	 * from raw CLI arguments.
	 *
	 * @param array<int, string> $cli_args CLI arguments excluding script name.
	 * @return array{0: string|null, 1: string|null} Pair of `[ $global_context, $local_context ]`.
	 */
	private static function extract_cli_contexts( array $cli_args ) {
		if ( ! empty( $cli_args[0] ) && preg_match( '#' . Configurator::ALIAS_REGEX . '#', $cli_args[0] ) ) {
			array_shift( $cli_args );
		}

		list( , , $global_assoc, $local_assoc ) = Configurator::extract_assoc( $cli_args );

		$global_context = null;
		foreach ( $global_assoc as $assoc ) {
			if ( 'context' === $assoc[0] ) {
				$global_context = is_string( $assoc[1] ) ? $assoc[1] : null;
			}
		}

		$local_context = null;
		foreach ( $local_assoc as $assoc ) {
			if ( 'context' === $assoc[0] ) {
				$local_context = is_string( $assoc[1] ) && '' !== $assoc[1] ? $assoc[1] : null;
			}
		}

		return array( $global_context, $local_context );
	}

	/**
	 * When --http=domain.com is passed as global arg, register REST for it
	 *
	 * @return void
	 */
	public static function load_remote_commands() {

		$http = self::get_http_target();
		if ( ! $http ) {
			return;
		}

		$api_url = self::auto_discover_api( $http );
		if ( ! $api_url ) {
			WP_CLI::error( "Couldn't auto-discover WP REST API endpoint from {$http}." );
		}
		assert( is_string( $api_url ) );
		$api_index = self::get_api_index( $api_url );
		if ( ! $api_index ) {
			WP_CLI::error( "Couldn't find index data from {$api_url}." );
		}

		assert( is_array( $api_index ) );

		// Keys unknown to WP-CLI, such as http_user, end up in extra_config rather than config.
		$extra_config = WP_CLI::get_runner()->extra_config;
		$auth         = self::resolve_auth( $http, is_array( $extra_config ) ? $extra_config : array() );

		if ( ! isset( $api_index['routes'] ) || ! is_array( $api_index['routes'] ) ) {
			WP_CLI::error( "No routes found in API index from {$api_url}." );
		}

		/** @var array<string, array<string, mixed>> $routes */
		$routes = $api_index['routes'];
		foreach ( $routes as $route => $route_data ) {
			if ( ! is_array( $route_data ) ) {
				continue;
			}
			if ( empty( $route_data['schema'] ) || ! is_array( $route_data['schema'] ) || empty( $route_data['schema']['title'] ) || ! is_string( $route_data['schema']['title'] ) ) {
				WP_CLI::debug( "No valid schema title found for {$route}, skipping REST command registration.", 'rest' );
				continue;
			}
			$name = $route_data['schema']['title'];
			/** @var array<string, mixed> $schema */
			$schema       = $route_data['schema'];
			$rest_command = new RestCommand( $name, $route, $schema );
			$rest_command->set_scope( 'http' );
			$rest_command->set_api_url( $api_url );
			$rest_command->set_auth( $auth );
			self::register_route_commands( $rest_command, (string) $route, $route_data, array( 'when' => 'before_wp_load' ) );
		}
	}

	/**
	 * Get the HTTP target from runtime or alias config.
	 *
	 * @return string|false
	 */
	private static function get_http_target() {
		$runner = WP_CLI::get_runner();

		if ( ! empty( $runner->config['http'] ) && is_string( $runner->config['http'] ) ) {
			return $runner->config['http'];
		}

		$alias   = is_string( $runner->alias ) ? $runner->alias : null;
		$aliases = is_array( $runner->aliases ) ? $runner->aliases : array();
		if ( ! $alias
			|| ! isset( $aliases[ $alias ] )
			|| ! is_array( $aliases[ $alias ] )
			|| empty( $aliases[ $alias ]['http'] )
			|| ! is_string( $aliases[ $alias ]['http'] ) ) {
			return false;
		}

		return $aliases[ $alias ]['http'];
	}

	/**
	 * Run after WordPress is loaded.
	 *
	 * @return void
	 */
	public static function after_wp_load() {
		if ( wp_installing() ) {
			return;
		}
		if ( ! class_exists( 'WP_REST_Server' ) ) {
			return;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		global $wp_rest_server;

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		$wp_rest_server = new WP_REST_Server();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init', $wp_rest_server );

		$request = new WP_REST_Request( 'GET', '/' );
		$request->set_param( 'context', 'help' );
		$response      = $wp_rest_server->dispatch( $request );
		$response_data = $response->get_data();
		if ( empty( $response_data ) ) {
			return;
		}

		if ( ! is_array( $response_data ) || ! isset( $response_data['routes'] ) || ! is_array( $response_data['routes'] ) ) {
			return;
		}
		/** @var array<string, array<string, mixed>> $routes */
		$routes = $response_data['routes'];
		foreach ( $routes as $route => $route_data ) {
			if ( ! is_array( $route_data ) ) {
				continue;
			}
			if ( empty( $route_data['schema'] ) || ! is_array( $route_data['schema'] ) || empty( $route_data['schema']['title'] ) || ! is_string( $route_data['schema']['title'] ) ) {
				WP_CLI::debug( "No valid schema title found for {$route}, skipping REST command registration.", 'rest' );
				continue;
			}
			$name = $route_data['schema']['title'];
			/** @var array<string, mixed> $schema */
			$schema       = $route_data['schema'];
			$rest_command = new RestCommand( $name, $route, $schema );
			self::register_route_commands( $rest_command, (string) $route, $route_data );
		}
	}

	/**
	 * Auto-discover the WP-API index from a given URL
	 *
	 * @param string $url
	 * @return string|false
	 */
	private static function auto_discover_api( $url ) {
		if ( false === stripos( $url, 'http://' ) && false === stripos( $url, 'https://' ) ) {
			$url = 'http://' . $url;
		}
		/** @var \WpOrg\Requests\Response $response */
		$response = Utils\http_request( 'HEAD', $url );
		if ( empty( $response->headers['link'] ) ) {
			return false;
		}
		$endpoint = self::discover_wp_api( $response->headers['link'] );
		if ( ! $endpoint ) {
			return false;
		}
		return $endpoint;
	}

	/**
	 * Discover WP-API endpoint from link headers
	 *
	 * @param string $link_headers
	 * @return string|false
	 */
	private static function discover_wp_api( $link_headers ) {
		if ( preg_match( '#<([^>]+)> *; *rel="https://api.w.org/"#', $link_headers, $matches ) ) {
			return $matches[1];
		}
		return false;
	}

	/**
	 * Get the index data from an API url
	 *
	 * @param string $api_url
	 * @return array<string, mixed>|false
	 */
	private static function get_api_index( $api_url ) {
		$query_char = false !== strpos( $api_url, '?' ) ? '&' : '?';
		$api_url   .= $query_char . 'context=help';
		/** @var \WpOrg\Requests\Response $response */
		$response = Utils\http_request( 'GET', $api_url );
		if ( empty( $response->body ) ) {
			return false;
		}
		/** @var array<string, mixed>|false $index */
		$index = json_decode( $response->body, true );
		if ( ! is_array( $index ) ) {
			return false;
		}
		return $index;
	}

	/**
	 * Resolve HTTP Basic Auth credentials from the available sources.
	 *
	 * Priority (highest wins):
	 *  1. Credentials embedded in the URL (user:pass@host).
	 *  2. WP_REST_CLI_AUTH_USER / WP_REST_CLI_AUTH_PASSWORD environment variables.
	 *  3. http_user / http_password keys in the WP-CLI config.
	 *
	 * @param string               $http   The URL passed to --http.
	 * @param array<string, mixed> $config Extra WP-CLI config, i.e. WP_CLI::get_runner()->extra_config.
	 * @return array<string, string> Auth array with 'type', 'username', 'password' keys, or empty array.
	 */
	public static function resolve_auth( $http, array $config = array() ) {
		$username = null;
		$password = '';

		// Lowest priority: wp-cli config (http_user / http_password).
		if ( isset( $config['http_user'] ) && is_scalar( $config['http_user'] ) && '' !== (string) $config['http_user'] ) {
			$username = (string) $config['http_user'];
			$password = isset( $config['http_password'] ) && is_scalar( $config['http_password'] ) ? (string) $config['http_password'] : '';
		}

		// Medium priority: environment variables.
		// An empty username is not valid for authentication, so we skip if it is empty.
		// An empty password is allowed (e.g. passwordless setups), consistent with URL embedding.
		$env_user = getenv( 'WP_REST_CLI_AUTH_USER' );
		if ( false !== $env_user && '' !== $env_user ) {
			$username     = $env_user;
			$env_password = getenv( 'WP_REST_CLI_AUTH_PASSWORD' );
			$password     = ( false !== $env_password ) ? $env_password : '';
		}

		// Highest priority: credentials embedded in the URL.
		// Ensure the URL has a scheme so parse_url() can extract user:pass correctly.
		if ( ! preg_match( '#^https?://#i', $http ) ) {
			$http = 'http://' . $http;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$bits = parse_url( $http );
		if ( isset( $bits['user'] ) && '' !== $bits['user'] ) {
			// parse_url() doesn't decode the userinfo, e.g. the spaces in an application password.
			$username = rawurldecode( $bits['user'] );
			$password = isset( $bits['pass'] ) ? rawurldecode( $bits['pass'] ) : '';
		}

		if ( null === $username ) {
			return array();
		}

		return array(
			'type'     => 'basic',
			'username' => $username,
			'password' => $password,
		);
	}

	/**
	 * Register WP-CLI commands for all endpoints on a route
	 *
	 * @param \WP_REST_CLI\RestCommand $rest_command
	 * @param string                   $route
	 * @param array<string, mixed>     $route_data
	 * @param array<string, mixed>     $command_args
	 * @return void
	 */
	private static function register_route_commands( $rest_command, $route, $route_data, $command_args = array() ) {

		if ( empty( $route_data['schema'] ) || ! is_array( $route_data['schema'] ) ) {
			return;
		}
		if ( empty( $route_data['schema']['title'] ) || ! is_string( $route_data['schema']['title'] ) ) {
			return;
		}

		$parent = "rest {$route_data['schema']['title']}";

		$supported_commands = array();
		if ( empty( $route_data['endpoints'] ) || ! is_array( $route_data['endpoints'] ) ) {
			return;
		}
		foreach ( $route_data['endpoints'] as $endpoint ) {

			preg_match_all( '#\([^\)]+\)#', $route, $matches );
			$resource_id   = ! empty( $matches[0] ) ? array_pop( $matches[0] ) : null;
			$trimmed_route = rtrim( $route );
			$is_singular   = $resource_id && substr( $trimmed_route, - strlen( $resource_id ) ) === $resource_id;

			if ( ! is_array( $endpoint ) ) {
				continue;
			}
			if ( empty( $endpoint['methods'] ) || ! is_array( $endpoint['methods'] ) ) {
				continue;
			}

			// List a collection
			if ( array( 'GET' ) === $endpoint['methods']
				&& ! $is_singular ) {
				$supported_commands['list'] = ( isset( $endpoint['args'] ) && is_array( $endpoint['args'] ) ) ? $endpoint['args'] : array();
			}

			// Create a specific resource
			if ( array( 'POST' ) === $endpoint['methods']
				&& ! $is_singular ) {
				$supported_commands['create'] = ( isset( $endpoint['args'] ) && is_array( $endpoint['args'] ) ) ? $endpoint['args'] : array();
			}

			// Get a specific resource
			if ( array( 'GET' ) === $endpoint['methods'] && $is_singular ) {
				$supported_commands['get'] = ( isset( $endpoint['args'] ) && is_array( $endpoint['args'] ) ) ? $endpoint['args'] : array();
			}

			// Update a specific resource
			if ( in_array( 'POST', $endpoint['methods'], true ) && $is_singular ) {
				$supported_commands['update'] = ( isset( $endpoint['args'] ) && is_array( $endpoint['args'] ) ) ? $endpoint['args'] : array();
			}

			// Delete a specific resource
			if ( array( 'DELETE' ) === $endpoint['methods'] && $is_singular ) {
				$supported_commands['delete'] = ( isset( $endpoint['args'] ) && is_array( $endpoint['args'] ) ) ? $endpoint['args'] : array();
			}
		}

		/** @var array<string, array<string, mixed>> $supported_commands */
		foreach ( $supported_commands as $command => $endpoint_args ) {

			$synopsis = array();
			if ( in_array( $command, array( 'delete', 'get', 'update' ), true ) ) {
				$synopsis[] = array(
					'name'        => 'id',
					'type'        => 'positional',
					'description' => 'The id for the resource.',
					'optional'    => false,
				);
			}

			foreach ( $endpoint_args as $name => $args ) {
				if ( ! is_array( $args ) ) {
					continue;
				}
				$arg_reg = array(
					'name'        => $name,
					'type'        => 'assoc',
					'description' => ! empty( $args['description'] ) ? $args['description'] : '',
					'optional'    => empty( $args['required'] ) ? true : false,
				);
				foreach ( array( 'enum', 'default' ) as $key ) {
					if ( isset( $args[ $key ] ) ) {
						$new_key             = 'enum' === $key ? 'options' : $key;
						$arg_reg[ $new_key ] = $args[ $key ];
					}
				}
				$synopsis[] = $arg_reg;
			}

			if ( in_array( $command, array( 'list', 'get' ), true ) ) {
				$synopsis[] = array(
					'name'        => 'fields',
					'type'        => 'assoc',
					'description' => 'Limit response to specific fields. Defaults to all fields.',
					'optional'    => true,
				);
				$synopsis[] = array(
					'name'        => 'field',
					'type'        => 'assoc',
					'description' => 'Get the value of an individual field.',
					'optional'    => true,
				);
				$synopsis[] = array(
					'name'        => 'format',
					'type'        => 'assoc',
					'description' => 'Render response in a particular format.',
					'optional'    => true,
					'default'     => 'table',
					'options'     => array(
						'table',
						'json',
						'csv',
						'ids',
						'yaml',
						'count',
						'headers',
						'body',
						'envelope',
					),
				);
			}

			if ( in_array( $command, array( 'create', 'update', 'delete' ), true ) ) {
				$synopsis[] = array(
					'name'        => 'porcelain',
					'type'        => 'flag',
					'description' => 'Output just the id when the operation is successful.',
					'optional'    => true,
				);
			}

			$methods = array(
				'list'   => 'list_items',
				'create' => 'create_item',
				'delete' => 'delete_item',
				'get'    => 'get_item',
				'update' => 'update_item',
			);

			$before_invoke = null;
			if ( empty( $command_args['when'] ) && WP_CLI::get_config( 'debug' ) ) {
				$before_invoke = function () {
					if ( ! defined( 'SAVEQUERIES' ) ) {
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
						define( 'SAVEQUERIES', true );
					}
				};
			}

			WP_CLI::add_command(
				"{$parent} {$command}",
				array( $rest_command, $methods[ $command ] ),
				array(
					'synopsis'      => $synopsis,
					'when'          => ! empty( $command_args['when'] ) ? $command_args['when'] : '',
					'before_invoke' => $before_invoke,
				)
			);

			if ( 'list' === $command ) {
				WP_CLI::add_command(
					"{$parent} diff",
					array( $rest_command, 'diff_items' ),
					array(
						'when' => ! empty( $command_args['when'] ) ? $command_args['when'] : '',
					)
				);
			}

			if ( 'create' === $command ) {
				// Reuse synopsis from 'create' command
				$generate_synopsis   = array();
				$generate_synopsis[] = array(
					'name'        => 'count',
					'type'        => 'assoc',
					'description' => 'Number of items to generate.',
					'optional'    => true,
					'default'     => 10,
				);
				$generate_synopsis[] = array(
					'name'        => 'format',
					'type'        => 'assoc',
					'description' => 'Render generation in specific format.',
					'optional'    => true,
					'default'     => 'progress',
					'options'     => array(
						'progress',
						'ids',
					),
				);
				// Reuse synopsis from 'create' command
				$generate_synopsis = array_merge( $generate_synopsis, $synopsis );
				WP_CLI::add_command(
					"{$parent} generate",
					array( $rest_command, 'generate_items' ),
					array(
						'synopsis' => $generate_synopsis,
						'when'     => ! empty( $command_args['when'] ) ? $command_args['when'] : '',
					)
				);
			}

			if ( 'update' === $command && array_key_exists( 'get', $supported_commands ) ) {
				$synopsis   = array();
				$synopsis[] = array(
					'name'        => 'id',
					'type'        => 'positional',
					'description' => 'The id for the resource.',
					'optional'    => false,
				);
				WP_CLI::add_command(
					"{$parent} edit",
					array( $rest_command, 'edit_item' ),
					array(
						'synopsis' => $synopsis,
						'when'     => ! empty( $command_args['when'] ) ? $command_args['when'] : '',
					)
				);
			}
		}
	}
}
