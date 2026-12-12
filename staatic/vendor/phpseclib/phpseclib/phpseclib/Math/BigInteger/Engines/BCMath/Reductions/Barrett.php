<?php

namespace Staatic\Vendor\phpseclib3\Math\BigInteger\Engines\BCMath\Reductions;

use Staatic\Vendor\phpseclib3\Math\BigInteger\Engines\BCMath\Base;
abstract class Barrett extends Base
{
    const VARIABLE = 0;
    const DATA = 1;
    protected static function reduce($n, $m)
    {
        static $cache = [self::VARIABLE => [], self::DATA => []];
        $m_length = strlen($m);
        if (strlen($n) > 2 * $m_length) {
            return self::BCMOD_THREE_PARAMS ? bcmod($n, $m, 0) : bcmod($n, $m);
        }
        if ($m_length < 5) {
            return self::regularBarrett($n, $m);
        }
        $correctionNeeded = \false;
        if ($m_length & 1) {
            $correctionNeeded = \true;
            $n .= '0';
            $m .= '0';
            $m_length++;
        }
        if (($key = array_search($m, $cache[self::VARIABLE])) === \false) {
            $key = count($cache[self::VARIABLE]);
            $cache[self::VARIABLE][] = $m;
            $lhs = '1' . str_repeat('0', $m_length + ($m_length >> 1));
            $u = bcdiv($lhs, $m, 0);
            $m1 = bcsub($lhs, bcmul($u, $m, 0), 0);
            $cache[self::DATA][] = ['u' => $u, 'm1' => $m1];
        } else {
            $cacheValues = $cache[self::DATA][$key];
            $u = $cacheValues['u'];
            $m1 = $cacheValues['m1'];
        }
        $cutoff = $m_length + ($m_length >> 1);
        $lsd = substr($n, -$cutoff);
        $msd = substr($n, 0, -$cutoff);
        $temp = bcmul($msd, $m1, 0);
        $n = bcadd($lsd, $temp, 0);
        $temp = substr($n, 0, -$m_length + 1);
        $temp = bcmul($temp, $u, 0);
        $temp = substr($temp, 0, -($m_length >> 1) - 1);
        $temp = bcmul($temp, $m, 0);
        $result = bcsub($n, $temp, 0);
        if ($result[0] == '-') {
            $temp = '1' . str_repeat('0', $m_length + 1);
            $result = bcadd($result, $temp, 0);
        }
        while (bccomp($result, $m, 0) >= 0) {
            $result = bcsub($result, $m, 0);
        }
        return $correctionNeeded && $result != '0' ? substr($result, 0, -1) : $result;
    }
    private static function regularBarrett($x, $n)
    {
        static $cache = [self::VARIABLE => [], self::DATA => []];
        $n_length = strlen($n);
        if (strlen($x) > 2 * $n_length) {
            return self::BCMOD_THREE_PARAMS ? bcmod($x, $n, 0) : bcmod($x, $n);
        }
        if (($key = array_search($n, $cache[self::VARIABLE])) === \false) {
            $key = count($cache[self::VARIABLE]);
            $cache[self::VARIABLE][] = $n;
            $lhs = '1' . str_repeat('0', 2 * $n_length);
            $cache[self::DATA][] = bcdiv($lhs, $n, 0);
        }
        $temp = substr($x, 0, -$n_length + 1);
        $temp = bcmul($temp, $cache[self::DATA][$key], 0);
        $temp = substr($temp, 0, -$n_length - 1);
        $r1 = substr($x, -$n_length - 1);
        $r2 = substr(bcmul($temp, $n, 0), -$n_length - 1);
        $result = bcsub($r1, $r2);
        if ($result[0] == '-') {
            $q = '1' . str_repeat('0', $n_length + 1);
            $result = bcadd($result, $q, 0);
        }
        while (bccomp($result, $n, 0) >= 0) {
            $result = bcsub($result, $n, 0);
        }
        return $result;
    }
}
