<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module\Deployer\SftpDeployer;

use Exception;
use Staatic\Vendor\phpseclib3\Crypt\PublicKeyLoader;
use Staatic\Vendor\phpseclib3\Exception\UnsupportedAlgorithmException;
use Staatic\Vendor\phpseclib3\Exception\UnsupportedCurveException;
use Staatic\Vendor\phpseclib3\Net\SFTP;
use Staatic\Framework\DeployStrategy\SftpHostKeyChangedException;
use Staatic\Framework\DeployStrategy\SftpHostKeyVerifier;
use Staatic\WordPress\Module\ModuleInterface;
use WP_Error;
use WP_REST_Request;

final class SftpStatusEndpoint implements ModuleInterface
{
    /**
     * @var SftpHostKeyStore
     */
    private $hostKeyStore;

    public const REST_NAMESPACE = 'staatic-sftp/v1';

    public const ENDPOINT = '/sftp-status';

    public function __construct(SftpHostKeyStore $hostKeyStore)
    {
        $this->hostKeyStore = $hostKeyStore;
    }

    public function hooks(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, self::ENDPOINT, [[
            'methods' => 'POST',
            'callback' => [$this, 'render'],
            'permission_callback' => [$this, 'permissionCallback'],
            'args' => []
        ]]);
    }

    /**
     * @param WP_REST_Request $request
     */
    public function render($request)
    {
        $params = json_decode($request->get_body(), \true);
        if (!isset($params['host']) || !isset($params['port']) || !isset($params['password']) && !isset($params['sshKey'])) {
            return new WP_Error('staatic', __('Invalid request', 'staatic'), [
                'status' => 400
            ]);
        }

        return rest_ensure_response([
            'status' => $this->testConnection(
                $params['host'],
                (int) $params['port'],
                $params['username'],
                $params['password'] ?: null,
                $params['sshKey'] ?: null,
                $params['sshKeyPassword'] ?: null
            )
        ]);
    }

    private function testConnection(
        string $host,
        int $port,
        string $username,
        ?string $password,
        ?string $sshKey,
        ?string $sshKeyPassword
    ): array
    {
        //!TODO: refactor, add test method to deploy strategy interface.
        $result = [
            'success' => \false,
            'message' => null,
            'detail' => null
        ];
        $verifier = $this->hostKeyStore->verifier();

        try {
            $sftp = new SFTP($host, $port);
            if (!$verifier->login(
                $sftp,
                $host,
                $port,
                $username,
                $sshKey ? PublicKeyLoader::load($sshKey, $sshKeyPassword ?: \false) : $password
            )) {
                throw new SftpLoginException('Login was unsuccessful.');
            }
            $result['success'] = \true;
            $result['message'] = sprintf(
                /* translators: 1: Current working directory. */
                __('Connection established (entry directory: "%s").', 'staatic'),
                esc_html($sftp->pwd())
            );
        } catch (SftpHostKeyChangedException $e) {
            $result['message'] = __('The host key of the SFTP server has changed, so Staatic did not log in.', 'staatic');
            $result['detail'] = $e->getMessage();

            return $result;
        } catch (SftpLoginException|UnsupportedCurveException|UnsupportedAlgorithmException $e) {
            $result['message'] = __('Unable to authenticate with the provided credentials.', 'staatic');
            $result['detail'] = $e->getMessage();
        } catch (Exception $e) {
            $result['message'] = __('Unable to connect; please try again later.', 'staatic');
            $result['detail'] = $e->getMessage();
        }
        if (($key = $verifier->presentedKey()) !== null) {
            $result['detail'] = trim(($result['detail'] ?? '') . ' ' . sprintf(
                /* translators: 1: Fingerprint and type of the host key. */
                __('Host key: %1$s.', 'staatic'),
                SftpHostKeyVerifier::describe($key)
            ));
        }

        return $result;
    }

    /**
     * @param WP_REST_Request $request
     */
    public function permissionCallback($request)
    {
        return current_user_can('staatic_manage_settings');
    }
}
