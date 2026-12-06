<?php

declare(strict_types=1);

/*
 * 本文件由 秋枫雁飞 编写，所有解释权归Aiweline所有。
 * 邮箱：aiweline@qq.com
 * 网址：aiweline.com
 * 论坛：https://bbs.aiweline.com
 */

namespace Weline\Order\Controller\Backend;

use Weline\Acl\Api\Authorization\BackendObjectAuthorizationGuardInterface;
use Weline\Acl\Api\Authorization\ObjectAction;
use Weline\Framework\Acl\Acl;
use Weline\Framework\App\Controller\BackendPageController;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Runtime\ScopeIdentity;
use Weline\Framework\Service\Query\FrontendQueryException;
use Weline\Order\Model\Order as OrderModel;
use Weline\Order\Service\OrderObjectAccessService;
use Weline\Order\Service\OrderObjectScopeService;
use Weline\Order\Service\OrderService;
use Weline\Order\Service\OrderStateMachine;

/**
 * 订单管理控制器
 */
#[Acl('Weline_Order::order_manage', '订单管理', 'cart', '订单管理', 'Weline_Backend::order_group')]
class Order extends BackendPageController
{
    private OrderService $orderService;
    private OrderStateMachine $stateMachine;
    
    public function __construct(ObjectManager $objectManager)
    {
        $this->orderService = $objectManager->getInstance(OrderService::class);
        $this->stateMachine = $objectManager->getInstance(OrderStateMachine::class);
    }
    
    /**
     * 订单列表页面
     */
    #[Acl('Weline_Order::order_list', '查看订单列表', 'list', '查看订单列表')]
    public function index()
    {
        $page = max(1, (int)($this->request->getParam('page') ?? 1));
        $pageSize = (int)($this->request->getParam('page_size') ?? 20);
        $pageSize = $pageSize > 0 ? min($pageSize, 100) : 20;
        
        $filters = [
            'page' => $page,
            'page_size' => $pageSize,
        ];
        
        // 搜索条件
        if ($status = $this->request->getParam('status')) {
            $filters['status'] = $status;
        }
        
        if ($customerId = $this->request->getParam('customer_id')) {
            $filters['customer_id'] = (int)$customerId;
        }
        
        if ($orderNumber = $this->request->getParam('order_number')) {
            $filters['order_number'] = $orderNumber;
        }
        
        if ($paymentStatus = $this->request->getParam('payment_status')) {
            $filters['payment_status'] = $paymentStatus;
        }
        
        if ($fulfillmentStatus = $this->request->getParam('fulfillment_status')) {
            $filters['fulfillment_status'] = $fulfillmentStatus;
        }

        $orderTypeRegistry = ObjectManager::getInstance(\Weline\Order\Service\CommerceOrderTypeRegistry::class);
        $orderTypeRows = $orderTypeRegistry->labelRows();
        $orderTypeFilter = strtolower(trim((string)$this->request->getParam('order_type', '')));
        if ($orderTypeFilter !== '' && $orderTypeRegistry->has($orderTypeFilter)) {
            $filters['order_type'] = $orderTypeFilter;
        } else {
            $orderTypeFilter = '';
        }

        $checkoutEntryFilter = strtolower(trim((string)$this->request->getParam('checkout_entry', '')));
        $checkoutEntryAllowed = ['checkout', 'express', 'quick_buy', 'helppay', 'unknown'];
        if ($checkoutEntryFilter !== '' && \in_array($checkoutEntryFilter, $checkoutEntryAllowed, true)) {
            $filters['checkout_entry'] = $checkoutEntryFilter;
        } else {
            $checkoutEntryFilter = '';
        }
        
        if ($keyword = trim((string)$this->request->getParam('keyword'))) {
            $filters['keyword'] = $keyword;
        }
        
        $loadFilters = $filters;
        unset($loadFilters['page'], $loadFilters['page_size']);
        $candidates = $this->orderService->getOrderList($loadFilters);
        $orders = [];
        $actionGrantVersions = [];
        $scopeService = ObjectManager::getInstance(OrderObjectScopeService::class);
        $guard = $this->objectAuthorizationGuard();
        foreach ($candidates as $candidate) {
            if (\is_array($candidate)) {
                $candidate = new OrderModel($candidate);
            }
            if (!$candidate instanceof OrderModel) {
                continue;
            }
            try {
                $scope = $scopeService->fromOrder($candidate);
            } catch (\Throwable) {
                continue;
            }
            if (!$guard->isAllowed(ObjectAction::LIST, $scope)) {
                continue;
            }
            $orders[] = $candidate;
            foreach ([ObjectAction::UPDATE, ObjectAction::REFUND, ObjectAction::FULFILL] as $action) {
                $result = $guard->check($action, $scope);
                if ($result->allowed) {
                    $actionGrantVersions[(int)$candidate->getId()][$action] = $result->matchedGrantVersion;
                }
            }
        }
        $total = \count($orders);
        $totalPages = (int)ceil($total / $pageSize);
        $orders = \array_slice($orders, ($page - 1) * $pageSize, $pageSize);
        $groupContexts = ObjectManager::getInstance(\Weline\Order\Service\CheckoutGroupSiblingPresenter::class)
            ->presentBatch($orders);
        
        $this->assign('orders', $orders);
        $this->assign('group_contexts', $groupContexts);
        $this->assign('total', $total);
        $this->assign('page', $page);
        $this->assign('page_size', $pageSize);
        $this->assign('total_pages', $totalPages);
        $this->assign('filters', $filters);
        $this->assign('order_type', $orderTypeFilter);
        $this->assign('order_type_rows', $orderTypeRows);
        $this->assign('order_type_registry', $orderTypeRegistry);
        $this->assign('checkout_entry', $checkoutEntryFilter);
        $this->assign('checkout_entry_rows', [
            ['code' => 'checkout', 'label' => (string)__('万能结账')],
            ['code' => 'express', 'label' => (string)__('快捷支付')],
            ['code' => 'quick_buy', 'label' => (string)__('快捷购买')],
            ['code' => 'helppay', 'label' => (string)__('找朋友代付')],
            ['code' => 'unknown', 'label' => (string)__('未标记')],
        ]);
        $this->assign('order_action_grant_versions', $actionGrantVersions);
        $this->assignBackendPageTitle((string)__('订单列表'));
        
        return $this->fetch();
    }
    
    /**
     * 订单详情页面
     */
    #[Acl('Weline_Order::order_view', '查看订单详情', 'eye', '查看订单详情')]
    public function view()
    {
        $orderId = (int)$this->request->getParam('id');
        
        try {
            $record = $this->requireOrder($orderId, ObjectAction::VIEW);
        } catch (FrontendQueryException $exception) {
            $this->request->getResponse()->setCode(403);

            return $exception->getMessage();
        }
        $this->markOrderMenuMessageRead($orderId);
        
        try {
            // 覆盖 BackendPageController 默认「WelineFramework Admin」，供顶栏 H1 / 面包屑末级使用。
            $this->assignBackendPageTitle((string)__('订单编辑'));
            $order = $record['order'];
            $items = $this->orderService->getOrderItems($orderId);
            $displayItems = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderLinePresenter::class)
                ->present($order, $items);

            // 支付记录由 Order 空槽 + Weline_Payment 部件/Hook 填充，禁止本控制器直灌。
            // 发货记录由 Order 空槽 + Weline_Shipping 部件/Hook 填充，禁止本控制器直灌。
            
            // 获取退款记录
            $refundService = ObjectManager::getInstance(\Weline\Order\Service\RefundService::class);
            $refunds = $refundService->getRefundHistory($orderId);
            
            // 获取发票记录
            $invoiceService = ObjectManager::getInstance(\Weline\Order\Service\InvoiceService::class);
            $invoices = $invoiceService->getInvoiceList($orderId);
            
            // 获取订单历史（模板兼容数组行）
            $historyModel = ObjectManager::getInstance(\Weline\Order\Model\OrderHistory::class);
            $history = $historyModel->reset()
                ->where(\Weline\Order\Model\OrderHistory::schema_fields_ORDER_ID, $orderId)
                ->order(\Weline\Order\Model\OrderHistory::schema_fields_CREATED_AT, 'DESC')
                ->select()
                ->fetchArray();
            
            // 获取可用状态转换
            $currentStatus = $order->getData(OrderModel::schema_fields_STATUS);
            $availableTransitions = $this->stateMachine->getAvailableTransitions($currentStatus);

            $customerPresent = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderListPresenter::class)
                ->present($order);
            $paymentChrome = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderPaymentChromePresenter::class)
                ->present($order);
            $groupContext = ObjectManager::getInstance(\Weline\Order\Service\CheckoutGroupSiblingPresenter::class)
                ->presentForOrder($order);

            $orderTypeRegistry = ObjectManager::getInstance(\Weline\Order\Service\CommerceOrderTypeRegistry::class);
            $orderTypeCode = strtolower(trim((string)$order->getData(OrderModel::schema_fields_ORDER_TYPE)));
            if ($orderTypeCode === '') {
                $orderTypeCode = \Weline\Order\Service\CommerceOrderTypeRegistry::CODE_TOC;
            }
            $orderTypeTone = $orderTypeRegistry->resolveBadgeTone($orderTypeCode);
            if ($orderTypeTone === 'muted') {
                $orderTypeTone = 'info';
            }
            $typePayloadRaw = (string)$order->getData(OrderModel::schema_fields_TYPE_PAYLOAD_JSON);
            $typePayload = [];
            if ($typePayloadRaw !== '') {
                $decoded = json_decode($typePayloadRaw, true);
                if (is_array($decoded)) {
                    $typePayload = $decoded;
                }
            }
            
            $this->assign('order', $order);
            $this->assign('items', $displayItems);
            $this->assign('customer_present', $customerPresent);
            $this->assign('group_context', $groupContext);
            $this->assign('payment_chrome', $paymentChrome);
            $this->assign('order_type', $orderTypeCode);
            $this->assign('order_type_label', $orderTypeRegistry->resolveLabel($orderTypeCode));
            $this->assign('order_type_tone', $orderTypeTone);
            $this->assign('type_payload', $typePayload);
            $this->assign('refunds', $refunds);
            $this->assign('invoices', $invoices);
            $this->assign('history', $history);
            $this->assignStatusFlow($order, $history, $orderId);
            $this->assignLifecycleStage($order);
            $this->assign('available_transitions', $availableTransitions);
            $this->assign('current_status', $currentStatus);
            $updateGrant = $this->objectAuthorizationGuard()->check(ObjectAction::UPDATE, $record['scope']);
            $this->assign(
                'expected_grant_version',
                $updateGrant->allowed ? $updateGrant->matchedGrantVersion : 0,
            );
            // 紧贴 fetch：避免中间逻辑/观察者把壳标题打回默认值
            $this->assignBackendPageTitle((string)__('订单编辑'));

            return $this->fetch();
            
        } catch (\Exception $e) {
            $this->getMessageManager()->addError($e->getMessage());
            $this->redirect('*/backend/order/index');
        }
    }
    
    /**
     * 订单编辑页面
     */
    #[Acl('Weline_Order::order_edit', '编辑订单', 'edit', '编辑订单')]
    public function edit()
    {
        $orderId = (int)$this->request->getParam('id');
        
        try {
            $record = $this->requireOrder($orderId, ObjectAction::VIEW);
        } catch (FrontendQueryException $exception) {
            $this->request->getResponse()->setCode(403);

            return $exception->getMessage();
        }
        $this->markOrderMenuMessageRead($orderId);
        
        try {
            // 覆盖 BackendPageController 默认「WelineFramework Admin」，供顶栏 H1 / 面包屑末级使用。
            $this->assignBackendPageTitle((string)__('订单编辑'));
            $order = $record['order'];
            $items = $this->orderService->getOrderItems($orderId);
            $displayItems = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderLinePresenter::class)
                ->present($order, $items);

            // 发货记录由「订单办理 → 发货」槽 + Weline_Shipping 部件填充，禁止本页直灌。

            $historyModel = ObjectManager::getInstance(\Weline\Order\Model\OrderHistory::class);
            $history = $historyModel->reset()
                ->where(\Weline\Order\Model\OrderHistory::schema_fields_ORDER_ID, $orderId)
                ->order(\Weline\Order\Model\OrderHistory::schema_fields_CREATED_AT, 'DESC')
                ->select()
                ->fetchArray();

            $customerPresent = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderListPresenter::class)
                ->present($order);

            $adjustService = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderCustomerAdjustService::class);
            $shippingRaw = $order->getData(OrderModel::schema_fields_SHIPPING_ADDRESS);
            $billingRaw = $order->getData(OrderModel::schema_fields_BILLING_ADDRESS);
            $shippingMap = \is_array($shippingRaw) ? $shippingRaw : (json_decode((string)$shippingRaw, true) ?: []);
            $billingMap = \is_array($billingRaw) ? $billingRaw : (json_decode((string)$billingRaw, true) ?: []);
            if (!\is_array($shippingMap)) {
                $shippingMap = [];
            }
            if (!\is_array($billingMap)) {
                $billingMap = [];
            }

            $totals = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderTotalsPresenter::class)
                ->present($order, $displayItems);

            $currentStatus = (string)$order->getData(OrderModel::schema_fields_STATUS);
            $availableTransitions = $this->stateMachine->getAvailableTransitions($currentStatus);

            $orderTypeRegistry = ObjectManager::getInstance(\Weline\Order\Service\CommerceOrderTypeRegistry::class);
            $orderTypeCode = strtolower(trim((string)$order->getData(OrderModel::schema_fields_ORDER_TYPE)));
            if ($orderTypeCode === '') {
                $orderTypeCode = \Weline\Order\Service\CommerceOrderTypeRegistry::CODE_TOC;
            }
            $orderTypeTone = $orderTypeRegistry->resolveBadgeTone($orderTypeCode);
            if ($orderTypeTone === 'muted') {
                $orderTypeTone = 'info';
            }
            $typePayloadRaw = (string)$order->getData(OrderModel::schema_fields_TYPE_PAYLOAD_JSON);
            $typePayload = [];
            if ($typePayloadRaw !== '') {
                $decoded = json_decode($typePayloadRaw, true);
                if (is_array($decoded)) {
                    $typePayload = $decoded;
                }
            }

            $customerId = (int)($order->getData(OrderModel::schema_fields_CUSTOMER_ID) ?? 0);
            $orderCustomerSelectValue = $customerId > 0 ? (string)$customerId : '';
            $orderCustomerSelectDisplay = trim(
                (string)($customerPresent['customer_name'] ?? '')
                . (
                    ($customerPresent['customer_email'] ?? '') !== ''
                        ? (' <' . (string)$customerPresent['customer_email'] . '>')
                        : ''
                )
            );

            $paymentChrome = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderPaymentChromePresenter::class)
                ->present($order);
            $groupContext = ObjectManager::getInstance(\Weline\Order\Service\CheckoutGroupSiblingPresenter::class)
                ->presentForOrder($order);

            $orderUuid = trim((string)$order->getData(OrderModel::schema_fields_ORDER_UUID));
            $adminAmountAdjustEnabled = false;
            if ($orderUuid !== '') {
                try {
                    $adminAmountAdjustEnabled = ObjectManager::getInstance(
                        \Weline\Order\Service\OrderAdminAmountAdjustmentShell::class,
                    )->canAdjustOrder($orderUuid);
                } catch (\Throwable) {
                    $adminAmountAdjustEnabled = false;
                }
            }

            $this->assign('order', $order);
            $this->assign('items', $displayItems);
            $this->assign('customer_present', $customerPresent);
            $this->assign('group_context', $groupContext);
            $this->assign('order_totals', $totals);
            $this->assign('shipping_form', $adjustService->addressFormValues($shippingMap));
            $this->assign('billing_form', $adjustService->addressFormValues($billingMap));
            $this->assign('payment_chrome', $paymentChrome);
            $this->assign('orderCustomerSelectValue', $orderCustomerSelectValue);
            $this->assign('orderCustomerSelectDisplay', $orderCustomerSelectDisplay);
            $this->assign('order_type', $orderTypeCode);
            $this->assign('order_type_label', $orderTypeRegistry->resolveLabel($orderTypeCode));
            $this->assign('order_type_tone', $orderTypeTone);
            $this->assign('type_payload', $typePayload);
            $this->assign('admin_amount_adjust_enabled', $adminAmountAdjustEnabled);
            $this->assign('history', $history);
            $this->assignStatusFlow($order, $history, $orderId, $paymentChrome);
            $this->assignLifecycleStage($order);
            $this->assign('current_status', $currentStatus);
            $this->assign('available_transitions', $availableTransitions);
            $updateGrant = $this->objectAuthorizationGuard()->check(ObjectAction::UPDATE, $record['scope']);
            $this->assign(
                'expected_grant_version',
                $updateGrant->allowed ? $updateGrant->matchedGrantVersion : 0,
            );
            $this->assignBackendPageTitle((string)__('订单编辑'));

            return $this->fetch();
            
        } catch (\Exception $e) {
            $this->getMessageManager()->addError($e->getMessage());
            $this->redirect('*/backend/order/index');
        }
    }

    /**
     * 后台金额调整：添加优惠小计项并重算应付。
     */
    #[Acl('Weline_Order::order_admin_amount_adjust', '调整订单金额', 'edit', '为批发等订单添加优惠小计项调整应付')]
    public function adjustAmount()
    {
        $orderId = (int)$this->request->getPost('order_id');
        $label = trim((string)$this->request->getPost('adjustment_label', ''));
        $note = trim((string)$this->request->getPost('adjustment_note', ''));
        $amountMajor = (float)$this->request->getPost('adjustment_amount', 0);
        $discountMinor = (int)round(max(0.0, $amountMajor) * 100);

        try {
            $record = $this->requireOrder($orderId, ObjectAction::UPDATE);
            $this->objectAuthorizationGuard()->requireSubmitForQuery(
                ObjectAction::UPDATE,
                $record['scope'],
                $this->expectedGrantVersion(),
            );
            $order = $record['order'];
            $orderUuid = trim((string)$order->getData(OrderModel::schema_fields_ORDER_UUID));
            if ($orderUuid === '') {
                throw new \RuntimeException((string)__('订单 UUID 缺失'));
            }
            $adminUserId = 0;
            try {
                $user = $this->session->getUser();
                if (\is_object($user) && method_exists($user, 'getId')) {
                    $adminUserId = (int)$user->getId();
                } elseif (\is_array($user)) {
                    $adminUserId = (int)($user['user_id'] ?? $user['id'] ?? 0);
                }
            } catch (\Throwable) {
                $adminUserId = 0;
            }
            ObjectManager::getInstance(\Weline\Order\Service\OrderAdminAmountAdjustmentShell::class)
                ->addDiscountLine($orderUuid, $label, $discountMinor, $note, $adminUserId);
            $this->getMessageManager()->addSuccess((string)__('金额调整已保存'));
        } catch (FrontendQueryException $exception) {
            $this->request->getResponse()->setCode(403);
            $this->getMessageManager()->addError($exception->getMessage());
        } catch (\Weline\Order\Service\OrderConflictException $e) {
            $this->getMessageManager()->addError($e->getMessage());
        } catch (\Exception $e) {
            $this->getMessageManager()->addError($e->getMessage());
        }

        $this->redirect('*/backend/order/edit' . ($orderId ? '?id=' . $orderId : ''));
    }

    /** Assign type-specific lifecycle stage (separate from order_type badge). */
    private function assignLifecycleStage(OrderModel $order): void
    {
        try {
            $stage = ObjectManager::getInstance(
                \Weline\Order\Service\OrderBackendLifecycleStageShell::class,
            )->presentForOrder($order);
        } catch (\Throwable) {
            $stage = null;
        }
        $this->assign('lifecycle_stage', \is_array($stage) ? $stage : null);
    }

    /**
     * 顶栏状态轨：订单头 + 退款案例（无渠道 API）。
     *
     * @param list<mixed> $history
     * @param array<string, mixed> $paymentChrome
     */
    private function assignStatusFlow(
        OrderModel $order,
        array $history,
        int $orderId,
        array $paymentChrome = [],
    ): void {
        if ($paymentChrome === []) {
            $paymentChrome = ObjectManager::getInstance(
                \Weline\Order\Service\BackendOrderPaymentChromePresenter::class,
            )->present($order);
        }
        $cases = (new \Weline\Order\Service\BackendOrderOpsPanelPresenter(
            ObjectManager::getInstance(\Weline\Order\Service\OrderTradeAdminCommandService::class),
        ))->refundPanel($orderId)['cases'];
        $this->assign(
            'status_flow',
            ObjectManager::getInstance(
                \Weline\Order\Service\BackendOrderStatusFlowPresenter::class,
            )->present($order, $history, $cases, $paymentChrome),
        );
    }

    /**
     * 管理订单异步办理面板（发货 / 退款 / 支付沟通片段）。
     */
    #[Acl('Weline_Order::order_edit', '编辑订单', 'edit', '编辑订单')]
    public function panel(): string
    {
        $orderId = (int)$this->request->getParam('id');
        $tab = strtolower(trim((string)$this->request->getParam('tab', 'shipment')));
        try {
            $record = $this->requireOrder($orderId, ObjectAction::VIEW);
        } catch (FrontendQueryException $exception) {
            $this->request->getResponse()->setCode(403);

            return $exception->getMessage();
        }

        $returnUrl = 'order/backend/order/edit?id=' . $orderId . '&tab=' . rawurlencode($tab);
        $presenter = new \Weline\Order\Service\BackendOrderOpsPanelPresenter(
            ObjectManager::getInstance(\Weline\Order\Service\OrderTradeAdminCommandService::class)
        );
        $scope = $record['scope'];

        if ($tab === 'refund') {
            $payload = $presenter->refundPanel($orderId);
            $grant = $this->objectAuthorizationGuard()->check(ObjectAction::REFUND, $scope);
            $grantVersion = $grant->allowed ? $grant->matchedGrantVersion : 0;
            foreach ($payload['candidates'] as &$row) {
                $row['expected_grant_version'] = $grantVersion;
            }
            unset($row);
            $this->assign('candidates', $payload['candidates']);
            $this->assign('cases', $payload['cases']);
            $this->assign('returnUrl', $returnUrl);

            return $this->template('Weline_Order::templates/backend/Order/panel/refund.phtml');
        }

        if ($tab === 'comms' || $tab === 'payment') {
            $this->assign('orderId', $orderId);

            return $this->template('Weline_Order::templates/backend/Order/panel/comms.phtml');
        }

        $payload = $presenter->shipmentPanel($orderId);
        $grant = $this->objectAuthorizationGuard()->check(ObjectAction::FULFILL, $scope);
        $grantVersion = $grant->allowed ? $grant->matchedGrantVersion : 0;
        foreach ($payload['candidates'] as &$row) {
            $row['expected_grant_version'] = $grantVersion;
        }
        unset($row);
        $this->assign('candidates', $payload['candidates']);
        $this->assign('progress', $payload['progress']);
        $this->assign('shipping_ref', $payload['shipping_ref'] ?? []);
        $this->assign('tracking_carriers', $payload['tracking_carriers'] ?? []);
        $this->assign('label_services', $payload['label_services'] ?? []);
        $this->assign('shipments', $payload['shipments'] ?? []);
        $this->assign('orderId', $orderId);
        $this->assign('fulfill_grant_version', $grantVersion);
        $this->assign('returnUrl', $returnUrl);

        return $this->template('Weline_Order::templates/backend/Order/panel/shipment.phtml');
    }
    
    /**
     * 保存订单
     */
    #[Acl('Weline_Order::order_save', '保存订单', 'save', '保存订单')]
    public function save()
    {
        $data = $this->request->getPost();
        $orderId = isset($data['order_id']) ? (int)$data['order_id'] : 0;
        
        try {
            if ($orderId) {
                $record = $this->requireOrder($orderId, ObjectAction::UPDATE);
                $this->objectAuthorizationGuard()->requireSubmitForQuery(
                    ObjectAction::UPDATE,
                    $record['scope'],
                    $this->expectedGrantVersion(),
                );
                $order = $record['order'];
                $adjustService = ObjectManager::getInstance(\Weline\Order\Service\BackendOrderCustomerAdjustService::class);
                $shippingRaw = $order->getData(OrderModel::schema_fields_SHIPPING_ADDRESS);
                $billingRaw = $order->getData(OrderModel::schema_fields_BILLING_ADDRESS);
                $shippingMap = \is_array($shippingRaw) ? $shippingRaw : (json_decode((string)$shippingRaw, true) ?: []);
                $billingMap = \is_array($billingRaw) ? $billingRaw : (json_decode((string)$billingRaw, true) ?: []);
                $payload = $adjustService->normalizeUpdatePayload(
                    $data,
                    \is_array($shippingMap) ? $shippingMap : [],
                    \is_array($billingMap) ? $billingMap : [],
                );
                $this->orderService->updateOrder($orderId, $payload);
                $message = \__('客户调整已保存');
            } else {
                $scope = ObjectManager::getInstance(OrderObjectScopeService::class)
                    ->fromExplicitCreate($data);
                $this->objectAuthorizationGuard()->requireSubmitForQuery(
                    ObjectAction::CREATE,
                    $scope,
                    $this->expectedGrantVersion(),
                );
                $order = $this->orderService->createOrder($data);
                $orderId = $order->getId();
                $message = \__('订单创建成功');
            }
            
            $this->getMessageManager()->addSuccess($message);
            $this->redirect('*/backend/order/edit?id=' . $orderId);
            
        } catch (FrontendQueryException $exception) {
            $this->request->getResponse()->setCode(403);
            $this->getMessageManager()->addError($exception->getMessage());
            $this->redirect('*/backend/order/edit' . ($orderId ? '?id=' . $orderId : ''));
        } catch (\Exception $e) {
            $this->getMessageManager()->addError($e->getMessage());
            $this->redirect('*/backend/order/edit' . ($orderId ? '?id=' . $orderId : ''));
        }
    }

    /**
     * 仅追加订单备注（不改状态）
     */
    #[Acl('Weline_Order::order_update_status', '更新订单状态', 'refresh', '更新订单状态')]
    public function addComment()
    {
        $orderId = (int)$this->request->getPost('order_id');
        $comment = trim((string)$this->request->getPost('comment', ''));
        $notifyCustomer = (bool)$this->request->getPost('notify_customer', false);

        try {
            $record = $this->requireOrder($orderId, ObjectAction::UPDATE);
            $this->objectAuthorizationGuard()->requireSubmitForQuery(
                ObjectAction::UPDATE,
                $record['scope'],
                $this->expectedGrantVersion(),
            );
            $this->orderService->addOrderComment($orderId, $comment, $notifyCustomer);
            $this->getMessageManager()->addSuccess(\__('备注已添加'));
        } catch (FrontendQueryException $exception) {
            $this->request->getResponse()->setCode(403);
            $this->getMessageManager()->addError($exception->getMessage());
        } catch (\Exception $e) {
            $this->getMessageManager()->addError($e->getMessage());
        }

        $this->redirect('*/backend/order/edit?id=' . $orderId);
    }
    
    /**
     * 取消订单
     */
    #[Acl('Weline_Order::order_cancel', '取消订单', 'close', '取消订单')]
    public function cancel()
    {
        $orderId = (int)$this->request->getParam('id');
        $reason = trim((string)$this->request->getPost('reason', ''));
        
        try {
            $record = $this->requireOrder($orderId, ObjectAction::UPDATE);
            $this->objectAuthorizationGuard()->requireSubmitForQuery(
                ObjectAction::UPDATE,
                $record['scope'],
                $this->expectedGrantVersion(),
            );
            $this->orderService->cancelOrder($orderId, $reason);
            $this->getMessageManager()->addSuccess(\__('订单取消成功'));
        } catch (FrontendQueryException $exception) {
            $this->request->getResponse()->setCode(403);
            $this->getMessageManager()->addError($exception->getMessage());
        } catch (\Exception $e) {
            $this->getMessageManager()->addError($e->getMessage());
        }
        
        $this->redirect('*/backend/order/edit?id=' . $orderId);
    }
    
    /**
     * 更新订单状态（method 前缀 post → 注册为 POST；勿用 update*，会被解析成非标准 UPDATE 动词，HTML 表单 POST 会 404）
     */
    #[Acl('Weline_Order::order_update_status', '更新订单状态', 'refresh', '更新订单状态')]
    public function postUpdateStatus()
    {
        $orderId = (int)$this->request->getPost('order_id');
        $newStatus = trim((string)$this->request->getPost('status'));
        $comment = trim((string)$this->request->getPost('comment', ''));
        $notifyCustomer = (bool)$this->request->getPost('notify_customer', false);
        
        if (!$newStatus) {
            $this->getMessageManager()->addError(\__('参数错误'));
            $this->redirect('*/backend/order/index');
            return;
        }
        
        try {
            $record = $this->requireOrder($orderId, ObjectAction::UPDATE);
            $this->objectAuthorizationGuard()->requireSubmitForQuery(
                ObjectAction::UPDATE,
                $record['scope'],
                $this->expectedGrantVersion(),
            );
            $this->stateMachine->transition($orderId, $newStatus, $comment, $notifyCustomer);
            $this->getMessageManager()->addSuccess(\__('订单状态更新成功'));
        } catch (FrontendQueryException $exception) {
            $this->request->getResponse()->setCode(403);
            $this->getMessageManager()->addError($exception->getMessage());
        } catch (\Exception $e) {
            $this->getMessageManager()->addError($e->getMessage());
        }
        
        $this->redirect('*/backend/order/edit?id=' . $orderId);
    }

    private function menuSignalActorId(): int
    {
        try {
            $users = ObjectManager::getInstance(\Weline\Backend\Api\Auth\BackendUserContextProviderInterface::class);
            $actor = $users->current();
            if ($actor !== null && (int)$actor->getId() > 0) {
                return (int)$actor->getId();
            }
        } catch (\Throwable $exception) {
            w_log_warning(
                '订单菜单信号操作者解析失败，回退登录用户：' . $exception->getMessage(),
                ['exception' => $exception::class],
                'order'
            );
        }

        return max(0, (int)$this->getLoginUserId());
    }

    private function markOrderMenuMessageRead(int $orderId): void
    {
        $userId = $this->menuSignalActorId();
        if ($orderId <= 0 || $userId <= 0 || !class_exists(\Weline\Admin\Service\BackendMenuSignalInbox::class)) {
            return;
        }
        try {
            ObjectManager::getInstance(\Weline\Admin\Service\BackendMenuSignalInbox::class)->markRead(
                \Weline\Order\Extends\Module\Weline_Admin\BackendMenuSignalProvider\OrderListMenuSignalProvider::MENU_SOURCE_ID,
                (string)$orderId,
                $userId,
            );
        } catch (\Throwable) {
        }
    }

    /**
     * 写入后台壳页标题（document title / 顶栏 H1 / 非精确菜单匹配时的面包屑末级）。
     * BackendPageController 默认是「WelineFramework Admin」，订单页必须覆盖。
     */
    private function assignBackendPageTitle(string $title): void
    {
        $title = trim($title);
        if ($title === '') {
            return;
        }
        // title / page_title / controller_title：顶栏 H1、面包屑末级、document <title>
        $this->assign('title', $title);
        $this->assign('page_title', $title);
        $this->assign('controller_title', $title);
        // 写入 meta，避免 Theme ControllerFetchFileBefore 用布局默认值盖掉控制器标题
        $meta = $this->getTemplate()->getData('meta');
        if (!\is_array($meta)) {
            $meta = [];
        }
        $meta['title'] = $title;
        $meta['controller_title'] = $title;
        $this->assign('meta', $meta);
        try {
            $this->request->setGet('theme_page_title', $title);
        } catch (\Throwable) {
        }
    }

    /**
     * @return array{order:OrderModel,scope:ScopeIdentity}
     */
    private function requireOrder(int $orderId, string $action): array
    {
        $record = ObjectManager::getInstance(OrderObjectAccessService::class)->find($orderId);
        if ($record === null) {
            $this->objectAuthorizationGuard()->denyForQuery($action, ScopeIdentity::global());
        }
        $this->objectAuthorizationGuard()->requireForQuery($action, $record['scope']);

        return $record;
    }

    private function objectAuthorizationGuard(): BackendObjectAuthorizationGuardInterface
    {
        return ObjectManager::getInstance(BackendObjectAuthorizationGuardInterface::class);
    }

    private function expectedGrantVersion(): int
    {
        $value = $this->request->getParam('expected_grant_version', 0);
        if (\is_int($value) && $value > 0) {
            return $value;
        }
        if (\is_string($value) && \preg_match('/^[1-9][0-9]*$/D', $value) === 1) {
            return (int)$value;
        }

        return 0;
    }
}
