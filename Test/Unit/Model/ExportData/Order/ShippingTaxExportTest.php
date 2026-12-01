<?php
declare(strict_types=1);

namespace BubbleHouse\Integration\Test\Unit\Model\ExportData\Order;

use ArrayIterator;
use BubbleHouse\Integration\Cron\RetryFailedMessages;
use BubbleHouse\Integration\Model\ConfigProvider;
use BubbleHouse\Integration\Model\ExportData\Customer\CustomerExtractor;
use BubbleHouse\Integration\Model\ExportData\Order\OrderExtractor;
use BubbleHouse\Integration\Model\ExportData\Order\ProductsMapper;
use BubbleHouse\Integration\Model\QueueLog;
use BubbleHouse\Integration\Model\QueueLogFactory;
use BubbleHouse\Integration\Model\ResourceModel\QueueLog as QueueLogResource;
use BubbleHouse\Integration\Model\ResourceModel\QueueLog\Collection;
use BubbleHouse\Integration\Model\ResourceModel\QueueLog\CollectionFactory;
use BubbleHouse\Integration\Model\Services\Auth\TokenAuthCreate;
use BubbleHouse\Integration\Model\Services\Connector\BubbleHouseRequest;
use BubbleHouse\Integration\Model\Services\QuoteDiscountService;
use BubbleHouse\Integration\Plugin\Magento\Sales\Model\ResourceModel\Order\OrderChangePlugin;
use BubbleHouse\Integration\Queue\OrderExportHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\State;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ShippingTaxExportTest extends TestCase
{
    public static function retryCases(): array
    {
        return [
            'shipping tax preserved' => ['0.7500'],
            'zero shipping tax preserved' => ['0.0000'],
            'legacy payload without shipping tax' => [null],
        ];
    }

    #[DataProvider('retryCases')]
    public function testRetryPreservesQueuedShippingTax(?string $shippingTax): void
    {
        $payload = [
            'id' => 123,
            'amount_full' => '38.5500',
            'amount_spent' => '38.5500',
            'amount_taxes' => '6.4250',
            'amount_shipping' => '3.7500',
            'items' => [],
        ];
        if ($shippingTax !== null) {
            $payload['amount_shipping_tax'] = $shippingTax;
        }
        $serializer = new Json();
        $originalBody = $serializer->serialize($payload);
        $log = $this->getMockBuilder(QueueLog::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $log->setData([
            'id' => 5,
            'message_type' => 'order',
            'message_body' => $originalBody,
            'store_id' => 2,
            'status' => 0,
        ]);
        $collection = $this->createMock(Collection::class);
        foreach (['addFieldToFilter', 'setOrder', 'setPageSize', 'setCurPage', 'load'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('getFirstItem')->willReturn($log);
        $collection->method('getIterator')->willReturn(new ArrayIterator([$log]));
        $collections = $this->createMock(CollectionFactory::class);
        $collections->expects(self::exactly(2))->method('create')->willReturn($collection);
        $resource = $this->createMock(QueueLogResource::class);
        $resource->expects(self::once())->method('save')->with($log)->willReturnSelf();
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('emulateAreaCode')
            ->willReturnCallback(fn ($area, $callback, $args) => $callback(...$args));
        $config = $this->createMock(ConfigProvider::class);
        $config->method('canExportOrders')->with(2)->willReturn(true);
        $config->method('getApiHost')->willReturn('example.test');
        $config->method('getShopSlug')->willReturn('test-shop');
        $config->method('isDebug')->willReturn(false);
        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->expects(self::never())->method('getById');
        $auth = $this->createMock(TokenAuthCreate::class);
        $auth->expects(self::once())->method('createShopToken')->with(2)->willReturn('test-token');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"ok":true}')]));
        $stack->push(Middleware::history($history));
        $request = new BubbleHouseRequest(
            $config, $auth, $serializer, new Client(['handler' => $stack]), new NullLogger()
        );
        $retry = new RetryFailedMessages(
            $request, $collections, $serializer, $resource, new NullLogger(),
            $state, $config, $customers, new CustomerExtractor($config)
        );

        $retry->execute();

        self::assertCount(1, $history);
        $http = $history[0]['request'];
        self::assertSame('POST', $http->getMethod());
        self::assertSame('/api/v2023061/test-shop/UpdateOrders4', $http->getUri()->getPath());
        self::assertSame(
            ['orders' => [$payload]],
            json_decode((string) $http->getBody(), true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertSame($originalBody, $log->getData('message_body'));
        self::assertSame(1, $log->getData('status'));
    }

    public static function exportCases(): array
    {
        return [
            'new order' => [null],
            'existing order update' => ['2026-11-27 12:00:00'],
        ];
    }

    #[DataProvider('exportCases')]
    public function testSavedOrderExportsShippingTax(?string $previousUpdate): void
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $order->setData([
            'entity_id' => 123,
            'store_id' => 2,
            'customer_email' => 'customer@example.test',
            'created_at' => '2026-11-27 12:00:00',
            'updated_at' => '2026-11-27 13:00:00',
            'status' => 'processing',
            'subtotal' => '28.3750',
            'grand_total' => '38.5500',
            'tax_amount' => '6.4250',
            'shipping_amount' => '3.7500',
            'shipping_tax_amount' => '0.7500',
        ]);
        $order->setOrigData('updated_at', $previousUpdate);

        $config = $this->createMock(ConfigProvider::class);
        $config->method('canExportOrders')->with(2)->willReturn(true);
        $config->method('getOrderIdSource')->willReturn('entity_id');
        $config->method('isCustomerBalanceEnabled')->willReturn(false);
        $config->method('getApiHost')->willReturn('example.test');
        $config->method('getShopSlug')->willReturn('test-shop');
        $config->method('isDebug')->willReturn(false);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(2);
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getName')->willReturn('Test Store');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->with(2)->willReturn($store);
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn(456);
        $customer->method('getEmail')->willReturn('customer@example.test');
        $customer->method('getCustomAttributes')->willReturn([]);
        $customers = $this->createMock(CustomerRepositoryInterface::class);
        $customers->method('get')->with('customer@example.test', 1)->willReturn($customer);
        $products = $this->createMock(ProductsMapper::class);
        $products->method('mapOrderItems')->with($order)->willReturn([]);
        $extractor = new OrderExtractor(
            $customers, $stores, $config, $products,
            $this->createStub(QuoteDiscountService::class), new NullLogger()
        );

        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"ok":true}')]));
        $stack->push(Middleware::history($history));
        $auth = $this->createMock(TokenAuthCreate::class);
        $auth->method('createShopToken')->with(2)->willReturn('test-token');
        $request = new BubbleHouseRequest(
            $config, $auth, new Json(), new Client(['handler' => $stack]), new NullLogger()
        );
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects(self::once())->method('get')->with(123)->willReturn($order);
        $log = $this->getMockBuilder(QueueLog::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $logs = $this->createMock(QueueLogFactory::class);
        $logs->method('create')->willReturn($log);
        $logResource = $this->createMock(QueueLogResource::class);
        $logResource->expects(self::exactly(2))->method('save')->with($log)->willReturnSelf();
        $handler = new OrderExportHandler(
            new NullLogger(), $orders, $request, $extractor,
            $logResource, $logs, new Json(), $stores, $config
        );

        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::once())->method('publish')
            ->with('bubblehouse.integration.order.export', 123)
            ->willReturnCallback(function ($topic, $orderId) use ($handler): void {
                $handler->process($orderId);
            });
        $plugin = new OrderChangePlugin($publisher, $config, new NullLogger());
        $resource = $this->createMock(OrderResource::class);
        self::assertSame($resource, $plugin->afterSave($resource, $resource, $order));

        self::assertCount(1, $history);
        $http = $history[0]['request'];
        self::assertSame('POST', $http->getMethod());
        self::assertSame('/api/v2023061/test-shop/UpdateOrders4', $http->getUri()->getPath());
        $body = json_decode((string) $http->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $body['orders']);
        $payload = $body['orders'][0];
        self::assertSame(123, $payload['id']);
        self::assertSame('0.7500', $payload['amount_shipping_tax']);
        self::assertSame('3.7500', $payload['amount_shipping']);
        self::assertSame('6.4250', $payload['amount_taxes']);
        self::assertSame('38.5500', $payload['amount_full']);
        self::assertSame('38.5500', $payload['amount_spent']);
        self::assertSame($payload, json_decode($log->getData('message_body'), true));
        self::assertSame(1, $log->getData('status'));
    }
}
