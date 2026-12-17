<?php

declare(strict_types=1);

namespace Printess\PrintessEditor\ViewModel;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Printess\PrintessEditor\Helper\Config;

/**
 * Tells the storefront whether Debug Mode is on (Stores › Configuration › Printess › Editor Appearance).
 */
class DebugMode implements ArgumentInterface
{
    public function __construct(
        private readonly Config $config
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->config->isDebugMode();
    }
}
