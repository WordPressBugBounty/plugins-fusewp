<?php

namespace FuseWP\Core\Integrations\Sendy;

class APIClass
{
    protected $installation_url;

    protected $api_key;

    public function __construct($installation_url, $api_key)
    {
        $this->api_key = $api_key;

        $this->installation_url = $installation_url;
    }

    /**
     * @param $endpoint
     * @param array $args
     * @param string $method
     *
     * @return array
     * @throws \Exception
     */
    public function make_request($endpoint, $args = [], $method = 'get')
    {
        $url = trailingslashit($this->installation_url) . $endpoint;

        $wp_args = [
            'method'  => strtoupper($method),
            'timeout' => 30
        ];

        $wp_args['body'] = array_merge(['api_key' => $this->api_key], $args);

        // Sendy is self-hosted, so the "Installation URL" is whatever the admin types in the Sendy
        // settings, and this request goes from the web server to that URL.
        //
        // The problem (server-side request forgery). On a multisite network, each site has its own
        // administrator, and they are not trusted with the server itself (only the super admin is).
        // Such an admin could enter an address that only the server can reach, not the internet, eg.
        //   http://127.0.0.1:8080/        a service listening on the server itself
        //   http://10.0.0.5/              another machine on the hosting company's private network
        //   http://169.254.169.254/...    the cloud provider's metadata service (can hold credentials)
        // The server would then POST to it, and the reply body is written to that site's Sync Logs,
        // so the admin could read responses from systems they otherwise have no access to.
        //
        // The fix. wp_safe_remote_request() is WordPress's guarded version of wp_remote_request(): it
        // refuses URLs that resolve to localhost or a private/reserved IP range, and ports other than
        // 80, 443 and 8080, returning a WP_Error instead of making the request. It is used on
        // multisite, where site admins are untrusted.
        //
        // On a single site, the administrator already controls the whole server (they can install
        // plugins and run code), so there's nothing to protect; plain wp_remote_request() is kept so a
        // Sendy installed on the same server or a private network (eg. http://192.168.1.20/sendy)
        // keeps working. A multisite network that does run Sendy on a private address can turn the
        // guard off with: add_filter('fusewp_sendy_use_safe_remote_request', '__return_false');
        $use_safe_request = apply_filters('fusewp_sendy_use_safe_remote_request', is_multisite());

        $response = $use_safe_request ? wp_safe_remote_request($url, $wp_args) : wp_remote_request($url, $wp_args);

        if (is_wp_error($response)) {
            throw new \Exception($response->get_error_message());
        }

        $response_http_code = wp_remote_retrieve_response_code($response);

        return ['status' => $response_http_code, 'body' => wp_remote_retrieve_body($response)];
    }

    /**
     * @param $endpoint
     * @param array $args
     *
     * @return array
     * @throws \Exception
     */
    public function post($endpoint, $args = [])
    {
        return $this->make_request($endpoint, $args, 'post');
    }
}