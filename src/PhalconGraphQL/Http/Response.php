<?php

namespace PhalconGraphQL\Http;

use PhalconApi\Http\Request;
use PhalconGraphQL\Constants\Services;
use PhalconGraphQL\Exception;

class Response extends \PhalconApi\Http\Response
{
    public function setErrorContent(\Exception $e, $developerInfo = false)
    {
        $di = $this->getDI();
        /** @var \PhalconApi\Helpers\ErrorHelper|null $errorHelper */
        $errorHelper = $di->has(Services::ERROR_HELPER) ? $di->get(Services::ERROR_HELPER) : null;

        $errorCode = $e->getCode();
        $definition = $errorHelper?->get($errorCode);
        $statusCode = $definition['statusCode'] ?? 500;

        $error = [
            'code' => $errorCode,
            'message' => $definition['message'] ?? 'Internal server error',
        ];

        if ($e instanceof Exception && $e->getUserInfo() != null) {
            $error['info'] = $e->getUserInfo();
        }

        if ($developerInfo === true) {

            /** @var Request $request */
            $request = $di->get(Services::REQUEST);
            $developerResponse = [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->getMethod() . ' ' . $request->getURI()
            ];

            if ($e instanceof Exception && $e->getDeveloperInfo() != null) {
                $developerResponse['info'] = $e->getDeveloperInfo();
            }

            $error['developer'] = $developerResponse;
        }

        $this->setJsonContent(['data' => null, 'errors' => [$error]]);
        $this->setStatusCode($statusCode);
    }
}
