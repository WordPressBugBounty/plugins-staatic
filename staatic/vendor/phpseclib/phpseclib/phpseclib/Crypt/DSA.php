<?php

namespace Staatic\Vendor\phpseclib3\Crypt;

use ReflectionClass;
use RuntimeException;
use InvalidArgumentException;
use UnexpectedValueException;
use Staatic\Vendor\phpseclib3\Crypt\Common\AsymmetricKey;
use Staatic\Vendor\phpseclib3\Crypt\DSA\Parameters;
use Staatic\Vendor\phpseclib3\Crypt\DSA\PrivateKey;
use Staatic\Vendor\phpseclib3\Crypt\DSA\PublicKey;
use Staatic\Vendor\phpseclib3\Exception\BadConfigurationException;
use Staatic\Vendor\phpseclib3\Exception\InsufficientSetupException;
use Staatic\Vendor\phpseclib3\Math\BigInteger;
abstract class DSA extends AsymmetricKey
{
    const ALGORITHM = 'DSA';
    protected $p;
    protected $q;
    protected $g;
    protected $y;
    protected $sigFormat;
    protected static $forcedEngine = null;
    protected $shortFormat;
    public static function createParameters($L = 2048, $N = 224)
    {
        self::initialize_static_variables();
        $class = new ReflectionClass(static::class);
        if ($class->isFinal()) {
            throw new RuntimeException('createParameters() should not be called from final classes (' . static::class . ')');
        }
        switch (\true) {
            case $N == 160:
            case $L == 2048 && $N == 224:
            case $L == 2048 && $N == 256:
            case $L == 3072 && $N == 256:
                break;
            default:
                throw new InvalidArgumentException('Invalid values for N and L');
        }
        $two = new BigInteger(2);
        $q = BigInteger::randomPrime($N);
        $divisor = $q->multiply($two);
        do {
            $x = BigInteger::random($L);
            list(, $c) = $x->divide($divisor);
            $p = $x->subtract($c->subtract(self::$one));
        } while ($p->getLength() != $L || !$p->isPrime());
        $p_1 = $p->subtract(self::$one);
        list($e) = $p_1->divide($q);
        $h = clone $two;
        while (\true) {
            $g = $h->powMod($e, $p);
            if (!$g->equals(self::$one)) {
                break;
            }
            $h = $h->add(self::$one);
        }
        $dsa = new Parameters();
        $dsa->p = $p;
        $dsa->q = $q;
        $dsa->g = $g;
        return $dsa;
    }
    public static function createKey(...$args)
    {
        self::initialize_static_variables();
        if (self::$forcedEngine == 'libsodium') {
            throw new BadConfigurationException('Engine ' . self::$forcedEngine . ' is forced but unsupported for DSA');
        }
        if (self::$forcedEngine == 'OpenSSL' && !defined('OPENSSL_KEYTYPE_DSA')) {
            throw new BadConfigurationException("Engine OpenSSL is forced but unsupported for DSA");
        }
        $class = new ReflectionClass(static::class);
        if ($class->isFinal()) {
            throw new RuntimeException('createKey() should not be called from final classes (' . static::class . ')');
        }
        if (count($args) == 2 && is_int($args[0]) && is_int($args[1])) {
            $params = self::createParameters($args[0], $args[1]);
        } elseif (count($args) == 1 && $args[0] instanceof Parameters) {
            $params = $args[0];
        } elseif (!count($args)) {
            $params = self::createParameters();
        } else {
            throw new InsufficientSetupException('Valid parameters are either two integers (L and N), a single DSA object or no parameters at all.');
        }
        if (self::$forcedEngine !== 'PHP' && defined('OPENSSL_KEYTYPE_DSA')) {
            $config = [];
            if (self::$configFile) {
                $config['config'] = self::$configFile;
            }
            $dsa = openssl_pkey_new($config + ['private_key_type' => \OPENSSL_KEYTYPE_DSA, 'p' => $params->p, 'q' => $params->q, 'g' => $params->g]);
            if ($dsa && openssl_pkey_export($dsa, $privatekeystr, null, $config)) {
                while (openssl_error_string() !== \false) {
                }
                return DSA::load($privatekeystr)->withHash($params->hash->getHash())->withSignatureFormat($params->shortFormat);
            } elseif (isset(self::$forcedEngine)) {
                throw new BadConfigurationException('Engine OpenSSL is forced but unsupported for DSA');
            }
        }
        $private = new PrivateKey();
        $private->p = $params->p;
        $private->q = $params->q;
        $private->g = $params->g;
        $private->x = BigInteger::randomRange(self::$one, $private->q->subtract(self::$one));
        $private->y = $private->g->powMod($private->x, $private->p);
        return $private->withHash($params->hash->getHash())->withSignatureFormat($params->shortFormat);
    }
    /**
     * @param mixed[] $components
     */
    protected static function onLoad($components)
    {
        $one = new BigInteger(1);
        $p = $components['p'];
        $q = $components['q'];
        $g = $components['g'];
        if ($p->compare($one) <= 0 || $q->compare($one) <= 0 || $g->compare($one) <= 0 || $g->compare($p) >= 0) {
            throw new UnexpectedValueException('DSA parameters are out of range');
        }
        if (isset($components['x']) && ($components['x']->compare(new BigInteger()) <= 0 || $components['x']->compare($q) >= 0)) {
            throw new UnexpectedValueException('The DSA private key is out of range');
        }
        if (isset($components['y']) && ($components['y']->compare($one) <= 0 || $components['y']->compare($p) >= 0)) {
            throw new UnexpectedValueException('The DSA public key is out of range');
        }
        if (!isset($components['x']) && !isset($components['y'])) {
            $new = new Parameters();
        } elseif (isset($components['x'])) {
            $new = new PrivateKey();
            $new->x = $components['x'];
        } else {
            $new = new PublicKey();
        }
        $new->p = $p;
        $new->q = $q;
        $new->g = $g;
        if (isset($components['y'])) {
            $new->y = $components['y'];
        }
        return $new;
    }
    protected function __construct()
    {
        $this->sigFormat = self::validatePlugin('Signature', 'ASN1');
        $this->shortFormat = 'ASN1';
        parent::__construct();
    }
    public function getLength()
    {
        return ['L' => $this->p->getLength(), 'N' => $this->q->getLength()];
    }
    public function getParameters()
    {
        $type = self::validatePlugin('Keys', 'PKCS1', 'saveParameters');
        $key = $type::saveParameters($this->p, $this->q, $this->g);
        return DSA::load($key, 'PKCS1')->withHash($this->hash->getHash())->withSignatureFormat($this->shortFormat);
    }
    public function withSignatureFormat($format)
    {
        $new = clone $this;
        $new->shortFormat = $format;
        $new->sigFormat = self::validatePlugin('Signature', $format);
        return $new;
    }
    public function getSignatureFormat()
    {
        return $this->shortFormat;
    }
}
