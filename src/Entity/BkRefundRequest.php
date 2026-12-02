<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * It is available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this file
 *
 *  @author    Buckaroo.nl <plugins@buckaroo.nl>
 *  @copyright Copyright (c) Buckaroo B.V.
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace Buckaroo\PrestaShop\Src\Entity;

use Doctrine\ORM\Mapping as ORM;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @ORM\Table(indexes={@ORM\Index(name="order_id_index", columns={"order_id"})}, uniqueConstraints={@ORM\UniqueConstraint(name="refund_key_unique", columns={"refund_key"})})
 *
 * @ORM\Entity()
 */
class BkRefundRequest
{
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    /**
     * @var int
     *
     * @ORM\Id
     *
     * @ORM\Column(name="id", type="integer")
     *
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private $id;

    /**
     * @var string
     *
     * @ORM\Column(name="status", type="string")
     */
    private $status;

    /**
     * @var float
     *
     * @ORM\Column(name="amount", type="float")
     */
    private $amount;

    /**
     * @var int
     *
     * @ORM\Column(name="order_id", type="integer")
     */
    private $orderId;

    /**
     * Unique per refund transaction; null when Buckaroo returned no key (a rejected request).
     *
     * @var string|null
     *
     * @ORM\Column(name="refund_key", type="string", nullable=true)
     */
    private $key;

    /**
     * @var string
     *
     * @ORM\Column(name="payment_key", type="string")
     */
    private $paymentKey;

    /**
     * @var array
     *
     * @ORM\Column(name="payload", type="json")
     */
    private $payload;

    /**
     * @var array
     *
     * @ORM\Column(name="data", type="json")
     */
    private $data;

    /**
     * @var \DateTime
     *
     * @ORM\Column(name="created_at", type="datetime")
     */
    private $createdAt;

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getOrderId(): int
    {
        return (int) $this->orderId;
    }

    public function getPaymentKey(): string
    {
        return (string) $this->paymentKey;
    }

    public function getPayload(): array
    {
        return (array) $this->payload;
    }

    public function getData(): array
    {
        return (array) $this->data;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function setOrderId(int $orderId): self
    {
        $this->orderId = $orderId;

        return $this;
    }

    public function setAmount(float $amount): self
    {
        $this->amount = $amount;

        return $this;
    }

    public function setKey(?string $key): self
    {
        $this->key = ($key === null || $key === '') ? null : $key;

        return $this;
    }

    public function setPaymentKey(string $paymentKey): self
    {
        $this->paymentKey = $paymentKey;

        return $this;
    }

    public function setPayload(array $payload): self
    {
        $this->payload = $payload;

        return $this;
    }

    public function setData(array $data): self
    {
        $this->data = $data;

        return $this;
    }

    public function setCreatedAt(\DateTime $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getAmount(): float
    {
        return $this->amount;
    }

    public function getKey(): string
    {
        return (string) $this->key;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }
}
