<?php

namespace Staatic\Vendor\phpseclib3\Crypt;

use ReflectionClass;
use RuntimeException;
use OutOfRangeException;
use LengthException;
use Staatic\Vendor\phpseclib3\Crypt\Common\AsymmetricKey;
use Staatic\Vendor\phpseclib3\Crypt\RSA\Formats\Keys\PSS;
use Staatic\Vendor\phpseclib3\Crypt\RSA\PrivateKey;
use Staatic\Vendor\phpseclib3\Crypt\RSA\PublicKey;
use Staatic\Vendor\phpseclib3\Exception\BadConfigurationException;
use Staatic\Vendor\phpseclib3\Exception\InconsistentSetupException;
use Staatic\Vendor\phpseclib3\Exception\UnsupportedAlgorithmException;
use Staatic\Vendor\phpseclib3\Math\BigInteger;
abstract class RSA extends AsymmetricKey
{
    const ALGORITHM = 'RSA';
    const ENCRYPTION_OAEP = 1;
    const ENCRYPTION_PKCS1 = 2;
    const ENCRYPTION_NONE = 4;
    const SIGNATURE_PSS = 16;
    const SIGNATURE_RELAXED_PKCS1 = 32;
    const SIGNATURE_PKCS1 = 64;
    protected $encryptionPadding = self::ENCRYPTION_OAEP;
    protected $signaturePadding = self::SIGNATURE_PSS;
    protected $hLen;
    protected $sLen;
    protected $label = '';
    protected $mgfHash;
    protected $mgfHLen;
    protected $modulus;
    protected $k;
    protected $exponent;
    private static $defaultExponent = 65537;
    protected static $enableBlinding = \true;
    protected static $autoSaltLength = \true;
    private static $smallestPrime = 4096;
    protected $publicExponent;
    protected static $forcedEngine = null;
    public static function setExponent($val)
    {
        self::$defaultExponent = $val;
    }
    public static function setSmallestPrime($val)
    {
        self::$smallestPrime = $val;
    }
    public static function createKey($bits = 2048)
    {
        self::initialize_static_variables();
        $class = new ReflectionClass(static::class);
        if ($class->isFinal()) {
            throw new RuntimeException('createKey() should not be called from final classes (' . static::class . ')');
        }
        if (self::$forcedEngine == 'libsodium' || self::$forcedEngine == 'OpenSSL' && !function_exists('openssl_pkey_new')) {
            throw new BadConfigurationException('Engine ' . self::$forcedEngine . ' is forced but unsupported for RSA');
        }
        $regSize = $bits >> 1;
        if ($regSize > self::$smallestPrime) {
            $num_primes = floor($bits / self::$smallestPrime);
            $regSize = self::$smallestPrime;
        } else {
            $num_primes = 2;
        }
        if ($num_primes == 2 && $bits >= 384 && self::$defaultExponent == 65537) {
            if (self::$forcedEngine !== 'PHP' && function_exists('openssl_pkey_new')) {
                $config = [];
                if (self::$configFile) {
                    $config['config'] = self::$configFile;
                }
                $rsa = openssl_pkey_new(['private_key_bits' => $bits] + $config);
                if (!$rsa || !openssl_pkey_export($rsa, $privatekeystr, null, $config)) {
                    if (isset(self::$forcedEngine)) {
                        throw new BadConfigurationException('Engine OpenSSL is forced but produced an error - ' . openssl_error_string());
                    }
                } else {
                    while (openssl_error_string() !== \false) {
                    }
                    return RSA::load($privatekeystr);
                }
            }
        }
        static $e;
        if (!isset($e)) {
            $e = new BigInteger(self::$defaultExponent);
        }
        do {
            $n = clone self::$one;
            $exponents = $coefficients = $primes = [];
            $lcm = ['top' => clone self::$one, 'bottom' => \false];
            for ($i = 1; $i <= $num_primes; $i++) {
                if ($i != $num_primes) {
                    $primes[$i] = BigInteger::randomPrime($regSize);
                } else {
                    $minMax = BigInteger::minMaxBits($bits);
                    $min = $minMax['min'];
                    $max = $minMax['max'];
                    list($min) = $min->divide($n);
                    $min = $min->add(self::$one);
                    list($max) = $max->divide($n);
                    $primes[$i] = BigInteger::randomRangePrime($min, $max);
                }
                if ($i > 2) {
                    $coefficients[$i] = $n->modInverse($primes[$i]);
                }
                $n = $n->multiply($primes[$i]);
                $temp = $primes[$i]->subtract(self::$one);
                $lcm['top'] = $lcm['top']->multiply($temp);
                $lcm['bottom'] = $lcm['bottom'] === \false ? $temp : $lcm['bottom']->gcd($temp);
            }
            list($temp) = $lcm['top']->divide($lcm['bottom']);
            $gcd = $temp->gcd($e);
            $i0 = 1;
        } while (!$gcd->equals(self::$one));
        $coefficients[2] = $primes[2]->modInverse($primes[1]);
        $d = $e->modInverse($temp);
        foreach ($primes as $i => $prime) {
            $temp = $prime->subtract(self::$one);
            $exponents[$i] = $e->modInverse($temp);
        }
        $privatekey = new PrivateKey();
        $privatekey->modulus = $n;
        $privatekey->k = $bits >> 3;
        $privatekey->publicExponent = $e;
        $privatekey->exponent = $d;
        $privatekey->primes = $primes;
        $privatekey->exponents = $exponents;
        $privatekey->coefficients = $coefficients;
        return $privatekey;
    }
    /**
     * @param mixed[] $components
     */
    protected static function onLoad($components)
    {
        $key = $components['isPublicKey'] ? new PublicKey() : new PrivateKey();
        $key->modulus = $components['modulus'];
        $key->publicExponent = $components['publicExponent'];
        $key->k = $key->modulus->getLengthInBytes();
        if ($components['isPublicKey'] || !isset($components['privateExponent'])) {
            $key->exponent = $key->publicExponent;
        } else {
            $key->privateExponent = $components['privateExponent'];
            $key->exponent = $key->privateExponent;
            $key->primes = $components['primes'];
            $key->exponents = $components['exponents'];
            $key->coefficients = $components['coefficients'];
        }
        if ($components['format'] == PSS::class) {
            if (isset($components['hash'])) {
                $key = $key->withHash($components['hash']);
            }
            if (isset($components['MGFHash'])) {
                $key = $key->withMGFHash($components['MGFHash']);
            }
            if (isset($components['saltLength'])) {
                $key = $key->withSaltLength($components['saltLength']);
            }
        }
        return $key;
    }
    protected function __construct()
    {
        parent::__construct();
        $this->hLen = $this->hash->getLengthInBytes();
        $this->mgfHash = new Hash('sha256');
        $this->mgfHLen = $this->mgfHash->getLengthInBytes();
    }
    protected function i2osp($x, $xLen)
    {
        if ($x === \false) {
            return \false;
        }
        $x = $x->toBytes();
        if (strlen($x) > $xLen) {
            throw new OutOfRangeException('Resultant string length out of range');
        }
        return str_pad($x, $xLen, chr(0), \STR_PAD_LEFT);
    }
    protected function os2ip($x)
    {
        return new BigInteger($x, 256);
    }
    protected function emsa_pkcs1_v1_5_encode($m, $emLen)
    {
        $h = $this->hash->hash($m);
        switch (str_replace('-', '/', $this->hash->getHash())) {
            case 'md2':
                $t = "0 0\f\x06\x08*\x86H\x86\xf7\r\x02\x02\x05\x00\x04\x10";
                break;
            case 'md5':
                $t = "0 0\f\x06\x08*\x86H\x86\xf7\r\x02\x05\x05\x00\x04\x10";
                break;
            case 'sha1':
                $t = "0!0\t\x06\x05+\x0e\x03\x02\x1a\x05\x00\x04\x14";
                break;
            case 'sha256':
                $t = "010\r\x06\t`\x86H\x01e\x03\x04\x02\x01\x05\x00\x04 ";
                break;
            case 'sha384':
                $t = "0A0\r\x06\t`\x86H\x01e\x03\x04\x02\x02\x05\x00\x040";
                break;
            case 'sha512':
                $t = "0Q0\r\x06\t`\x86H\x01e\x03\x04\x02\x03\x05\x00\x04@";
                break;
            case 'sha224':
                $t = "0-0\r\x06\t`\x86H\x01e\x03\x04\x02\x04\x05\x00\x04\x1c";
                break;
            case 'sha512/224':
                $t = "0-0\r\x06\t`\x86H\x01e\x03\x04\x02\x05\x05\x00\x04\x1c";
                break;
            case 'sha512/256':
                $t = "010\r\x06\t`\x86H\x01e\x03\x04\x02\x06\x05\x00\x04 ";
                break;
            case 'sha3/224':
                $t = "0-0\r\x06\t`\x86H\x01e\x03\x04\x02\x07\x05\x00\x04\x1c";
                break;
            case 'sha3/256':
                $t = "010\r\x06\t`\x86H\x01e\x03\x04\x02\x08\x05\x00\x04 ";
                break;
            case 'sha3/384':
                $t = "0A0\r\x06\t`\x86H\x01e\x03\x04\x02\t\x05\x00\x040";
                break;
            case 'sha3/512':
                $t = "0Q0\r\x06\t`\x86H\x01e\x03\x04\x02\n\x05\x00\x04@";
                break;
            default:
                throw new UnsupportedAlgorithmException($this->hash->getHash() . ' is not supported by PKCS#1 v1.5');
        }
        $t .= $h;
        $tLen = strlen($t);
        if ($emLen < $tLen + 11) {
            throw new LengthException('Intended encoded message length too short');
        }
        $ps = str_repeat(chr(0xff), $emLen - $tLen - 3);
        $em = "\x00\x01{$ps}\x00{$t}";
        return $em;
    }
    protected function emsa_pkcs1_v1_5_encode_without_null($m, $emLen)
    {
        $h = $this->hash->hash($m);
        switch (str_replace('-', '/', $this->hash->getHash())) {
            case 'sha1':
                $t = "0\x1f0\x07\x06\x05+\x0e\x03\x02\x1a\x04\x14";
                break;
            case 'sha256':
                $t = "0/0\v\x06\t`\x86H\x01e\x03\x04\x02\x01\x04 ";
                break;
            case 'sha384':
                $t = "0?0\v\x06\t`\x86H\x01e\x03\x04\x02\x02\x040";
                break;
            case 'sha512':
                $t = "0O0\v\x06\t`\x86H\x01e\x03\x04\x02\x03\x04@";
                break;
            case 'sha224':
                $t = "0+0\v\x06\t`\x86H\x01e\x03\x04\x02\x04\x04\x1c";
                break;
            case 'sha512/224':
                $t = "0+0\v\x06\t`\x86H\x01e\x03\x04\x02\x05\x04\x1c";
                break;
            case 'sha512/256':
                $t = "0/0\v\x06\t`\x86H\x01e\x03\x04\x02\x06\x04 ";
                break;
            case 'sha3/224':
                $t = "0+0\v\x06\t`\x86H\x01e\x03\x04\x02\x07\x04\x1c";
                break;
            case 'sha3/256':
                $t = "0/0\v\x06\t`\x86H\x01e\x03\x04\x02\x08\x04 ";
                break;
            case 'sha3/384':
                $t = "0?0\v\x06\t`\x86H\x01e\x03\x04\x02\t\x040";
                break;
            case 'sha3/512':
                $t = "0O0\v\x06\t`\x86H\x01e\x03\x04\x02\n\x04@";
                break;
            default:
                throw new UnsupportedAlgorithmException('md2 and md5 require NULLs');
        }
        $t .= $h;
        $tLen = strlen($t);
        if ($emLen < $tLen + 11) {
            throw new LengthException('Intended encoded message length too short');
        }
        $ps = str_repeat(chr(0xff), $emLen - $tLen - 3);
        $em = "\x00\x01{$ps}\x00{$t}";
        return $em;
    }
    protected function mgf1($mgfSeed, $maskLen)
    {
        $t = '';
        $count = ceil($maskLen / $this->mgfHLen);
        for ($i = 0; $i < $count; $i++) {
            $c = pack('N', $i);
            $t .= $this->mgfHash->hash($mgfSeed . $c);
        }
        return substr($t, 0, $maskLen);
    }
    public function getLength()
    {
        return !isset($this->modulus) ? 0 : $this->modulus->getLength();
    }
    public function withHash($hash)
    {
        $new = clone $this;
        switch (str_replace('-', '/', strtolower($hash))) {
            case 'md2':
            case 'md5':
            case 'sha1':
            case 'sha256':
            case 'sha384':
            case 'sha512':
            case 'sha224':
            case 'sha512/224':
            case 'sha512/256':
            case 'sha3/224':
            case 'sha3/256':
            case 'sha3/384':
            case 'sha3/512':
                $new->hash = new Hash($hash);
                break;
            default:
                throw new UnsupportedAlgorithmException("The only supported hash algorithms are: md2, md5, sha1, sha256, sha384, sha512, sha224, sha512/224, sha512/256 - {$hash} provided");
        }
        $new->hLen = $new->hash->getLengthInBytes();
        return $new;
    }
    public function withMGFHash($hash)
    {
        $new = clone $this;
        switch (str_replace('-', '/', strtolower($hash))) {
            case 'md2':
            case 'md5':
            case 'sha1':
            case 'sha256':
            case 'sha384':
            case 'sha512':
            case 'sha224':
            case 'sha512/224':
            case 'sha512/256':
            case 'sha3/224':
            case 'sha3/256':
            case 'sha3/384':
            case 'sha3/512':
                $new->mgfHash = new Hash($hash);
                break;
            default:
                throw new UnsupportedAlgorithmException("The only supported hash algorithms are: md2, md5, sha1, sha256, sha384, sha512, sha224, sha512/224, sha512/256 - {$hash} provided");
        }
        $new->mgfHLen = $new->mgfHash->getLengthInBytes();
        return $new;
    }
    public function getMGFHash()
    {
        return clone $this->mgfHash;
    }
    public function withSaltLength($sLen)
    {
        $new = clone $this;
        $new->sLen = $sLen;
        return $new;
    }
    public function getSaltLength()
    {
        return $this->sLen !== null ? $this->sLen : $this->hLen;
    }
    public function withLabel($label)
    {
        $new = clone $this;
        $new->label = $label;
        return $new;
    }
    public function getLabel()
    {
        return $this->label;
    }
    public function withPadding($padding)
    {
        $masks = [self::ENCRYPTION_OAEP, self::ENCRYPTION_PKCS1, self::ENCRYPTION_NONE];
        $encryptedCount = 0;
        $selected = 0;
        foreach ($masks as $mask) {
            if ($padding & $mask) {
                $selected = $mask;
                $encryptedCount++;
            }
        }
        if ($encryptedCount > 1) {
            throw new InconsistentSetupException('Multiple encryption padding modes have been selected; at most only one should be selected');
        }
        $encryptionPadding = $selected;
        $masks = [self::SIGNATURE_PSS, self::SIGNATURE_RELAXED_PKCS1, self::SIGNATURE_PKCS1];
        $signatureCount = 0;
        $selected = 0;
        foreach ($masks as $mask) {
            if ($padding & $mask) {
                $selected = $mask;
                $signatureCount++;
            }
        }
        if ($signatureCount > 1) {
            throw new InconsistentSetupException('Multiple signature padding modes have been selected; at most only one should be selected');
        }
        $signaturePadding = $selected;
        $new = clone $this;
        if ($encryptedCount) {
            $new->encryptionPadding = $encryptionPadding;
        }
        if ($signatureCount) {
            $new->signaturePadding = $signaturePadding;
        }
        return $new;
    }
    public function getPadding()
    {
        return $this->signaturePadding | $this->encryptionPadding;
    }
    public static function enableBlinding()
    {
        static::$enableBlinding = \true;
    }
    public static function disableBlinding()
    {
        static::$enableBlinding = \false;
    }
    public static function enableSaltLengthDiscovery()
    {
        static::$autoSaltLength = \true;
    }
    public static function disableSaltLengthDiscovery()
    {
        static::$autoSaltLength = \false;
    }
    protected function handleOpenSSL($func, $message, $signature = null)
    {
        switch ($func) {
            case 'openssl_verify':
            case 'openssl_sign':
                $paddingType = 'signaturePadding';
                break;
            case 'openssl_public_encrypt':
            case 'openssl_private_decrypt':
                $paddingType = 'encryptionPadding';
        }
        if (self::$forcedEngine === 'libsodium') {
            throw new BadConfigurationException('Engine libsodium is not supported for RSA');
        }
        if (isset(self::$forcedEngine) && self::$forcedEngine !== 'PHP' && $this->{$paddingType} === self::SIGNATURE_RELAXED_PKCS1) {
            throw new BadConfigurationException('Only the PHP engine can be used with relaxed PKCS1 padding');
        }
        if (self::$forcedEngine !== 'PHP') {
            if (self::$forcedEngine === 'OpenSSL' && !function_exists($func)) {
                throw new BadConfigurationException('Engine OpenSSL is forced but unavailable for RSA');
            }
            if ($this->{$paddingType} === self::SIGNATURE_PSS) {
                $create = $func === 'openssl_sign';
                switch (\true) {
                    case !defined('OPENSSL_PKCS1_PSS_PADDING'):
                        $error = 'Engine OpenSSL is forced but PSS encryption requires PHP >= 8.5.0';
                        break;
                    case $this->hash->getHash() !== $this->mgfHash->getHash():
                        $error = 'Engine OpenSSL is forced but can\'t be used because the Hash and MGF Hash do not match';
                        break;
                    case !$create && !static::$autoSaltLength:
                        $error = 'Engine OpenSSL is forced but auto calculation of the salt length is disabled';
                        break;
                    case $create && $this->getSaltLength() !== $this->hLen:
                        $error = 'Engine OpenSSL is forced but can\'t be used because the salt length doesn\'t match the hash length';
                        break;
                    case $create && $this->getLength() < 8 * (2 * $this->getSaltLength() + 2):
                        $error = 'Engine OpenSSL is forced but can\'t be used for PSS signing because the key is too small for OpenSSL to use the configured salt length';
                        break;
                    case $create && \OPENSSL_VERSION_NUMBER < 0x30100000:
                        $error = 'Engine OpenSSL is forced but can\'t be used for PSS signing because OpenSSL < 3.1.0 defaults to the maximum salt length instead of the hash length';
                        break;
                }
            }
            if ($this->{$paddingType} === self::SIGNATURE_PKCS1 && $func === 'openssl_verify') {
                $error = 'Engine OpenSSL is forced but can\'t be used with PKCS1 signature verification because OpenSSL requires NULL be present whereas phpseclib doesn\'t';
            }
            if ($this->{$paddingType} === self::ENCRYPTION_OAEP) {
                switch (\true) {
                    case $this->hash->getHash() !== $this->mgfHash->getHash():
                        $error = 'Engine OpenSSL is forced but can\'t be used because the Hash and MGF Hash do not match';
                        break;
                    case $this->hash->getHash() !== 'sha1' && \PHP_VERSION_ID < 80500:
                        $error = 'Engine OpenSSL is forced but non-sha1 hashes are only supported on PHP 8.5.0+';
                        break;
                    case strlen($this->label):
                        $error = 'Engine OpenSSL is forced but can\'t be used because the label is not the empty string';
                }
            }
            if (isset($error)) {
                if (self::$forcedEngine === 'OpenSSL') {
                    throw new BadConfigurationException($error);
                }
            } elseif ($paddingType === 'signaturePadding') {
                switch (\true) {
                    case $this->signaturePadding === self::SIGNATURE_PSS && defined('OPENSSL_PKCS1_PSS_PADDING'):
                    case $this->signaturePadding !== self::SIGNATURE_PSS && function_exists($func):
                        $key = $this instanceof PrivateKey ? $this->withPassword()->toString('PKCS8') : $this->toString('PKCS8');
                        if ($func === 'openssl_sign' && strpos($key, 'PUBLIC') !== \false) {
                            if (self::$forcedEngine === 'OpenSSL') {
                                throw new BadConfigurationException('Engine OpenSSL is forced but cannot be used because the private key does not have the prime components within it');
                            }
                            break;
                        }
                        $hash = $this->hash->getHash();
                        set_error_handler(function ($errno, $errstr) {
                            throw new BadConfigurationException("Engine OpenSSL is forced but got error: {$errstr}");
                        });
                        try {
                            $result = $this->signaturePadding === self::SIGNATURE_PSS ? $func($message, $signature, $key, $hash, \OPENSSL_PKCS1_PSS_PADDING) : $func($message, $signature, $key, $hash);
                        } catch (BadConfigurationException $e) {
                            if (self::$forcedEngine === 'OpenSSL') {
                                throw $e;
                            }
                            $result = \false;
                        } finally {
                            restore_error_handler();
                        }
                        if ($func === 'openssl_verify') {
                            if ($result === -1 || $result === \false) {
                                throw new BadConfigurationException('Engine OpenSSL is forced but was unable to verify signature because of ' . openssl_error_string());
                            }
                            return (bool) $result;
                        }
                        if ($result) {
                            return $signature;
                        }
                        if (self::$forcedEngine === 'OpenSSL') {
                            throw new BadConfigurationException('Engine OpenSSL is forced but was unable to create signature because of ' . openssl_error_string());
                        }
                }
            } else if ($this->encryptionPadding !== self::ENCRYPTION_OAEP || \PHP_VERSION_ID >= 80500) {
                $key = $this instanceof PrivateKey ? $this->withPassword()->toString('PKCS8') : $this->toString('PKCS8');
                if ($func === 'openssl_private_decrypt' && strpos($key, 'PUBLIC') !== \false) {
                    if ($this->encryptionPadding === self::ENCRYPTION_OAEP) {
                        if (self::$forcedEngine === 'OpenSSL') {
                            throw new BadConfigurationException('Engine OpenSSL is forced but cannot be used because openssl_public_decrypt() doesn\'t have a hash parameter like openssl_private_decrypt() does');
                        }
                        return null;
                    }
                    $func = 'openssl_public_decrypt';
                }
                if ($this->encryptionPadding === self::ENCRYPTION_PKCS1 && \OPENSSL_VERSION_NUMBER >= 0x30200000) {
                    if (self::$forcedEngine === 'OpenSSL') {
                        throw new BadConfigurationException('Engine OpenSSL is forced but cannot be used to decrypt PKCS1 encrypted strings with OpenSSL 3.2.0+');
                    }
                    return null;
                }
                $hash = $this->hash->getHash();
                $output = '';
                switch ($this->encryptionPadding) {
                    case self::ENCRYPTION_NONE:
                    case self::ENCRYPTION_PKCS1:
                        $padding = $this->encryptionPadding === self::ENCRYPTION_NONE ? \OPENSSL_NO_PADDING : \OPENSSL_PKCS1_PADDING;
                        set_error_handler(function ($errno, $errstr) {
                            throw new BadConfigurationException("Engine OpenSSL is forced but got error: {$errstr}");
                        });
                        try {
                            $result = $func($message, $output, $key, $padding);
                        } catch (BadConfigurationException $e) {
                            if (self::$forcedEngine === 'OpenSSL') {
                                throw $e;
                            }
                            $result = \false;
                        } finally {
                            restore_error_handler();
                        }
                        break;
                    default:
                        $result = $func($message, $output, $key, \OPENSSL_PKCS1_OAEP_PADDING, $hash);
                }
                if ($result) {
                    return $output;
                }
            }
            return null;
        }
    }
}
