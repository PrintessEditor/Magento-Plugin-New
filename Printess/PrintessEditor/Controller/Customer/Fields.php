<?php

declare(strict_types=1);

namespace Printess\PrintessEditor\Controller\Customer;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;
use Printess\PrintessEditor\Model\CustomerFields\UserDataProvider;
use Printess\PrintessEditor\Model\CustomerFields\BucknerDataProvider;
use Psr\Log\LoggerInterface;

/**
 * UDP-03 / Buckner prefill: Printess form field values of the logged-in customer, e.g.
 * {"formFields":[{"name":"RM_CUST","value":"K-12345"},{"name":"firstName","value":"Sam"}]}. Guests get an empty list.
 *
 * GET product=<id> (optional): the account data mapped by that product ("Prefill user data").
 * Buckner's authenticated customer / selected company fields (incl. RM_CUST from the company) override them.
 *
 * Separate request because product pages come from the full-page cache and must not contain customer data.
 */
class Fields implements HttpGetActionInterface
{
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly CustomerSession $customerSession,
        private readonly StoreManagerInterface $storeManager,
        private readonly RequestInterface $request,
        private readonly UserDataProvider $userDataProvider,
        private readonly BucknerDataProvider $bucknerDataProvider,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute()
    {
        $fields = [];
        if ($this->customerSession->isLoggedIn()) {
            $customerId = (int) $this->customerSession->getCustomerId();
            $storeId = (int) $this->storeManager->getStore()->getId();
            $productId = (int) $this->request->getParam('product');
            if ($productId > 0) {
                try {
                    array_push($fields, ...$this->userDataProvider->getFormFields($customerId, $productId, $storeId));
                } catch (\Throwable $e) {
                    $this->logger->error('Printess prefill: user data could not be read', [
                        'product_id' => $productId,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }
        }
        if ($this->customerSession->isLoggedIn()) {
            try {
                array_push($fields, ...$this->bucknerDataProvider->getFormFields());
            } catch (\Throwable $e) {
                // Do not expose product defaults as though they were
                // the current company's data on a failure.
                $this->logger->error('Printess Buckner: customer context unavailable');
                array_push($fields, ...$this->bucknerDataProvider->getEmptyFormFields());
            }
        }
        // Collapse duplicates so the endpoint itself has the same precedence as the editor.
        $byName = [];
        foreach ($fields as $field) {
            $byName[$field['name']] = $field;
        }
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        return $result->setData(['formFields' => array_values($byName)]);
    }
}
