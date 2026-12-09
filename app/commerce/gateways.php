<?php
declare(strict_types=1);

namespace LiteBBS\Commerce;

use RuntimeException;
use Throwable;

final class Gateways
{
    /** @return array{url:string,qr:string,payload:string} */
    public static function launch(array $order, array $viewer): array
    {
        return match ((string)$order['gateway']) {
            'alipay' => ['url'=>self::alipayPageUrl($order), 'qr'=>'', 'payload'=>''],
            'epay' => ['url'=>self::epayUrl($order), 'qr'=>'', 'payload'=>''],
            'wechat' => self::wechatNative($order),
            default => throw new RuntimeException('该支付方式不可用'),
        };
    }

    private static function alipayPageUrl(array $order): string
    {
        $settings = [
            'app_id' => Settings::get('alipay_app_id'),
            'private' => Settings::get('alipay_private_key'),
            'gateway' => Settings::get('alipay_gateway', 'https://openapi.alipay.com/gateway.do'),
        ];
        if ($settings['app_id'] === '' || $settings['private'] === '') throw new RuntimeException('支付宝支付未配置');
        $biz = [
            'out_trade_no' => (string)$order['order_no'],
            'total_amount' => Money::decimal((int)$order['amount_cents']),
            'subject' => text_slice((string)$order['title'], 0, 120),
            'product_code' => 'FAST_INSTANT_TRADE_PAY',
            'timeout_express' => Settings::orderTtlMinutes().'m',
        ];
        $params = [
            'app_id' => $settings['app_id'],
            'method' => 'alipay.trade.page.pay',
            'format' => 'JSON',
            'charset' => 'utf-8',
            'sign_type' => 'RSA2',
            'timestamp' => gmdate('Y-m-d H:i:s'),
            'version' => '1.0',
            'notify_url' => Settings::absolute('/pay/notify/alipay'),
            'return_url' => Settings::absolute('/pay/return/alipay'),
            'biz_content' => json_encode($biz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
        $params['sign'] = Crypto::sign(self::signContent($params, ['sign']), $settings['private']);
        return rtrim($settings['gateway'], '?&').'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private static function epayUrl(array $order): string
    {
        $url = Settings::get('epay_url');
        $pid = Settings::get('epay_pid');
        $key = Settings::get('epay_key');
        if ($url === '' || $pid === '' || $key === '') throw new RuntimeException('聚合支付未配置');
        $params = [
            'pid' => $pid,
            'type' => Settings::get('epay_type', 'alipay'),
            'out_trade_no' => (string)$order['order_no'],
            'notify_url' => Settings::absolute('/pay/notify/epay'),
            'return_url' => Settings::absolute('/pay/return/epay'),
            'name' => text_slice((string)$order['title'], 0, 120),
            'money' => Money::decimal((int)$order['amount_cents']),
            'sitename' => (string)(\load_config()['site'] ?? 'LiteBBS'),
        ];
        $params['sign'] = self::epaySign($params, $key);
        $params['sign_type'] = 'MD5';
        return rtrim($url, '?&').'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{url:string,qr:string,payload:string} */
    private static function wechatNative(array $order): array
    {
        $mchId = Settings::get('wechat_mch_id');
        $appId = Settings::get('wechat_app_id');
        $serial = Settings::get('wechat_serial_no');
        $private = Settings::get('wechat_private_key');
        if ($mchId === '' || $serial === '' || $private === '' || $appId === '') throw new RuntimeException('微信支付未配置');
        $body = json_encode([
            'appid' => $appId,
            'mchid' => $mchId,
            'description' => text_slice((string)$order['title'], 0, 120),
            'out_trade_no' => (string)$order['order_no'],
            'notify_url' => Settings::absolute('/pay/notify/wechat'),
            'amount' => ['total'=>(int)$order['amount_cents'], 'currency'=>'CNY'],
            'time_expire' => gmdate('Y-m-d\TH:i:sP', strtotime((string)$order['expires_at'].' UTC')),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $path = '/v3/pay/transactions/native';
        $timestamp = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $message = "POST\n{$path}\n{$timestamp}\n{$nonce}\n{$body}\n";
        $signature = Crypto::sign($message, $private);
        $authorization = 'WECHATPAY2-SHA256-RSA2048 '
            .'mchid="'.$mchId.'",'
            .'nonce_str="'.$nonce.'",'
            .'signature="'.$signature.'",'
            .'timestamp="'.$timestamp.'",'
            .'serial_no="'.$serial.'"';
        $response = self::postJson('https://api.mch.weixin.qq.com'.$path, $body, [
            'Authorization: '.$authorization,
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: LiteBBS-Commerce/1.0',
        ]);
        $codeUrl = (string)($response['code_url'] ?? '');
        if ($codeUrl === '') throw new RuntimeException('微信支付未返回二维码，请稍后重试');
        return ['url'=>'', 'qr'=>QrSvg::svg($codeUrl), 'payload'=>$codeUrl];
    }

    /** @param array<string,mixed> $params */
    public static function verifyAlipay(array $params): array
    {
        $signature = (string)($params['sign'] ?? '');
        $publicKey = Settings::get('alipay_public_key');
        if ($signature === '' || $publicKey === '') throw new RuntimeException('支付宝回调缺少签名配置');
        if (!Crypto::verify(self::signContent($params, ['sign', 'sign_type']), $signature, $publicKey)) {
            throw new RuntimeException('支付宝签名校验失败');
        }
        $expectedApp = Settings::get('alipay_app_id');
        if ($expectedApp !== '' && (string)($params['app_id'] ?? '') !== $expectedApp) throw new RuntimeException('支付宝应用标识不匹配');
        $status = (string)($params['trade_status'] ?? '');
        if (!in_array($status, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) throw new RuntimeException('支付宝交易尚未成功');
        $orderNo = (string)($params['out_trade_no'] ?? '');
        if (!preg_match('/^[A-Za-z0-9]{8,40}$/D', $orderNo)) throw new RuntimeException('支付宝订单号无效');
        $amount = Money::parse((string)($params['total_amount'] ?? '0'), false);
        return ['order_no'=>$orderNo, 'trade_no'=>(string)($params['trade_no'] ?? ''), 'amount_cents'=>$amount, 'gateway'=>'alipay'];
    }

    /** @param array<string,mixed> $params */
    public static function verifyEpay(array $params): array
    {
        $signature = strtolower((string)($params['sign'] ?? ''));
        $key = Settings::get('epay_key');
        if ($signature === '' || $key === '') throw new RuntimeException('聚合支付回调缺少签名配置');
        $expected = self::epaySign($params, $key);
        if (!hash_equals($expected, $signature)) throw new RuntimeException('聚合支付签名校验失败');
        if ((string)($params['trade_status'] ?? '') !== 'TRADE_SUCCESS') throw new RuntimeException('聚合支付交易尚未成功');
        $orderNo = (string)($params['out_trade_no'] ?? '');
        if (!preg_match('/^[A-Za-z0-9]{8,40}$/D', $orderNo)) throw new RuntimeException('聚合支付订单号无效');
        $amount = Money::parse((string)($params['money'] ?? '0'), false);
        return ['order_no'=>$orderNo, 'trade_no'=>(string)($params['trade_no'] ?? ''), 'amount_cents'=>$amount, 'gateway'=>'epay'];
    }

    public static function verifyWechat(string $rawBody, array $server): array
    {
        $platformKey = Settings::get('wechat_platform_public_key');
        if ($platformKey !== '') {
            $signature = (string)($server['HTTP_WECHATPAY_SIGNATURE'] ?? '');
            $timestamp = (string)($server['HTTP_WECHATPAY_TIMESTAMP'] ?? '');
            $nonce = (string)($server['HTTP_WECHATPAY_NONCE'] ?? '');
            if ($signature === '' || $timestamp === '' || $nonce === '') throw new RuntimeException('微信回调缺少签名');
            if (abs(time() - (int)$timestamp) > 300) throw new RuntimeException('微信回调时间戳过期');
            $message = $timestamp."\n".$nonce."\n".$rawBody."\n";
            if (!Crypto::verify($message, $signature, $platformKey)) throw new RuntimeException('微信回调签名校验失败');
        }
        $apiKey = Settings::get('wechat_api_v3_key');
        if (strlen($apiKey) < 32) throw new RuntimeException('微信 APIv3 密钥未配置');
        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !isset($payload['resource']) || !is_array($payload['resource'])) throw new RuntimeException('微信回调数据格式无效');
        $resource = $payload['resource'];
        $ciphertext = base64_decode((string)($resource['ciphertext'] ?? ''), true);
        if (!is_string($ciphertext) || strlen($ciphertext) < 17) throw new RuntimeException('微信回调密文无效');
        $tag = substr($ciphertext, -16);
        $cipher = substr($ciphertext, 0, -16);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', substr($apiKey, 0, 32), OPENSSL_RAW_DATA, (string)($resource['nonce'] ?? ''), $tag, (string)($resource['associated_data'] ?? ''));
        if (!is_string($plain)) throw new RuntimeException('微信回调解密失败');
        $data = json_decode($plain, true);
        if (!is_array($data)) throw new RuntimeException('微信回调内容无效');
        if ((string)($data['trade_state'] ?? '') !== 'SUCCESS') throw new RuntimeException('微信交易尚未成功');
        $orderNo = (string)($data['out_trade_no'] ?? '');
        if (!preg_match('/^[A-Za-z0-9]{8,40}$/D', $orderNo)) throw new RuntimeException('微信订单号无效');
        $amount = (int)($data['amount']['total'] ?? 0);
        if ($amount <= 0) throw new RuntimeException('微信支付金额无效');
        return ['order_no'=>$orderNo, 'trade_no'=>(string)($data['transaction_id'] ?? ''), 'amount_cents'=>$amount, 'gateway'=>'wechat'];
    }

    /** @param array<string,mixed> $params */
    public static function alipayReturnOrderNo(array $params): string
    {
        $signature = (string)($params['sign'] ?? '');
        $publicKey = Settings::get('alipay_public_key');
        if ($signature === '' || $publicKey === '' || !Crypto::verify(self::signContent($params, ['sign', 'sign_type']), $signature, $publicKey)) {
            throw new RuntimeException('支付宝返回签名无效');
        }
        $expectedApp = Settings::get('alipay_app_id');
        if ($expectedApp !== '' && (string)($params['app_id'] ?? '') !== $expectedApp) throw new RuntimeException('支付宝应用标识不匹配');
        $orderNo = (string)($params['out_trade_no'] ?? '');
        if (!preg_match('/^[A-Za-z0-9]{8,40}$/D', $orderNo)) throw new RuntimeException('支付宝订单号无效');
        return $orderNo;
    }

    /** @param array<string,mixed> $params */
    public static function epayReturnOrderNo(array $params): string
    {
        $signature = strtolower((string)($params['sign'] ?? ''));
        $key = Settings::get('epay_key');
        if ($signature === '' || $key === '' || !hash_equals(self::epaySign($params, $key), $signature)) throw new RuntimeException('聚合支付返回签名无效');
        $orderNo = (string)($params['out_trade_no'] ?? '');
        if (!preg_match('/^[A-Za-z0-9]{8,40}$/D', $orderNo)) throw new RuntimeException('聚合支付订单号无效');
        return $orderNo;
    }

    /** @param array<string,mixed> $params @param list<string> $exclude */
    public static function signContent(array $params, array $exclude): string
    {
        unset($params['sign']);
        foreach ($exclude as $name) unset($params[$name]);
        ksort($params, SORT_STRING);
        $pairs = [];
        foreach ($params as $key => $value) {
            if (is_array($value) || is_object($value)) continue;
            $value = (string)$value;
            if ($value === '') continue;
            $pairs[] = $key.'='.$value;
        }
        return implode('&', $pairs);
    }

    /** @param array<string,mixed> $params */
    public static function epaySign(array $params, string $key): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params, SORT_STRING);
        $pairs = [];
        foreach ($params as $name => $value) {
            if (is_array($value) || is_object($value)) continue;
            $value = (string)$value;
            if ($value === '') continue;
            $pairs[] = $name.'='.$value;
        }
        return md5(implode('&', $pairs).$key);
    }

    /** @return array<string,mixed> */
    private static function postJson(string $url, string $body, array $headers): array
    {
        if (!str_starts_with($url, 'https://')) throw new RuntimeException('支付接口必须使用 HTTPS');
        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            if ($curl === false) throw new RuntimeException('支付网络初始化失败');
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $response = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_error($curl);
            curl_close($curl);
            if (!is_string($response)) throw new RuntimeException('支付接口不可达'.($error !== '' ? '：'.$error : ''));
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => implode("\r\n", $headers)."\r\n",
                    'content' => $body,
                    'timeout' => 6,
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $response = @file_get_contents($url, false, $context);
            $status = 0;
            if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string)$http_response_header[0], $match)) $status = (int)$match[1];
            if (!is_string($response)) throw new RuntimeException('支付接口不可达');
        }
        $decoded = json_decode($response, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            $message = is_array($decoded) ? (string)($decoded['message'] ?? $decoded['error'] ?? '') : '';
            throw new RuntimeException('支付接口返回异常'.($message !== '' ? '：'.text_slice($message, 0, 160) : ''));
        }
        return $decoded;
    }
}
