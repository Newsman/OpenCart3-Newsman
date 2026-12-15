<?php

namespace Newsman\Export\Retriever;

use Newsman\Export\Order\Mapper as OrderMapper;

/**
 * Class Export Retriever Send Orders
 *
 * @class \Newsman\Export\Retriever\SendOrders
 * @deprecated
 */
class SendOrders extends BaseOrders implements RetrieverInterface {
	/**
	 * Default batch page size
	 */
	public const DEFAULT_PAGE_SIZE = 200;

	/**
	 * Default batch API size: orders sent to NewsMAN in one remarketing.saveOrders call
	 */
	public const BATCH_SIZE = 1000;

	/**
	 * Orders read from the database at a time (the orders of a call are read in pages, to keep memory low)
	 */
	public const READ_PAGE_SIZE = 200;

	/**
	 * Calls to remarketing.saveOrders allowed in RATE_LIMIT_SECONDS, for each NewsMAN account.
	 * NewsMAN allows 30 calls a minute to remarketing.saveOrders and remarketing.saveOrdersFromXML together.
	 */
	public const RATE_LIMIT_CALLS = 20;

	/**
	 * Window of the rate limit, in seconds
	 */
	public const RATE_LIMIT_SECONDS = 60;

	/**
	 * Error code of NewsMAN when a call is refused for its rate limit
	 */
	public const RATE_LIMIT_API_ERROR_CODE = 15;

	/**
	 * Calls of one batch refused for the rate limit before the export stops
	 */
	public const RATE_LIMIT_MAX_ATTEMPTS = 3;

	/**
	 * Order Mapper
	 *
	 * @var OrderMapper
	 */
	protected $order_mapper;

	/**
	 * Class construct
	 */
	public function __construct($registry) {
		parent::__construct($registry);
		$this->order_mapper = new OrderMapper($registry);
	}

	/**
	 * Process send orders retriever
	 *
	 * @param array    $data Data to filter entities, to save entities, other.
	 * @param null|int $store_id
	 *
	 * @return array
	 */
	public function process($data = array(), $store_id = null) {
		$data['default_page_size'] = self::DEFAULT_PAGE_SIZE;

		$this->stores_urls[$store_id] = $this->getConfigStoreBaseUrl($store_id);
		$this->setupImageDimensions($store_id);

		$this->event->trigger('newsman/export_retriever_orders_process_params/before', array(&$data, $store_id));
		$parameters = $this->processListParameters($data, $store_id);
		$this->event->trigger('newsman/export_retriever_orders_process_params/after', array(&$parameters, $data, $store_id));

		$this->logger->info(sprintf('Send orders %s, store ID %s', print_r($parameters, true), $store_id));

		$start = isset($parameters['start']) ? (int)$parameters['start'] : 0;
		$limit = isset($parameters['limit']) ? (int)$parameters['limit'] : self::DEFAULT_PAGE_SIZE;
		$end = $start + max(1, $limit);
		$page_size = $this->getReadPageSize();
		$batch_size = $this->getBatchSize();

		$pending = array();
		$count_read = 0;
		$count_orders = 0;
		$count = 0;
		$stopped = false;
		$api_results = array();
		$offset = $start;

		// The orders are read a page at a time and sent in batches of $batch_size orders per call.
		while ($offset < $end && !$stopped) {
			$page_parameters = $parameters;
			$page_parameters['start'] = $offset;
			$page_parameters['limit'] = min($page_size, $end - $offset);
			$orders = $this->getOrders($page_parameters, $store_id);
			$read = count($orders);
			$count_read += $read;
			$offset += $page_parameters['limit'];

			foreach ($orders as $order) {
				try {
					$pending[] = $this->processOrder($order, $store_id);
					++$count_orders;
				} catch (\Exception $e) {
					$this->logger->logException($e);
				}
			}
			unset($orders);

			$read_all = $read < $page_parameters['limit'] || $offset >= $end;
			$pending_count = count($pending);
			while ($pending_count > 0 && ($pending_count >= $batch_size || $read_all)) {
				$batch = array_splice($pending, 0, $batch_size);
				$pending_count = count($pending);
				$outcome = $this->sendBatch($batch, $store_id);
				if ('sent' === $outcome['status']) {
					$api_results[] = $outcome['result'];
					$count += count($batch);
				} elseif ('stopped' === $outcome['status']) {
					$stopped = true;
					break;
				}
			}

			if ($read_all) {
				break;
			}
		}

		if (0 === $count_read) {
			return array();
		}

		$this->logger->info(sprintf('Sent %d orders, store ID %s', $count, $store_id));

		$status = sprintf(
			'Sent to NewsMAN %d orders out of a total of %d.',
			$count,
			$count_orders
		);
		if ($stopped) {
			$status .= ' The rate limit of NewsMAN was reached: the export stopped, call it again later to send the remaining orders.';
		}

		return array(
			'status'  => $status,
			'results' => $api_results,
		);
	}

	/**
	 * Send one batch of orders to remarketing.saveOrders, within the NewsMAN rate limit.
	 * The export waits for the rate limit: it runs in a request from NewsMAN or from a cron, never in a customer's page.
	 *
	 * @param array    $batch Orders.
	 * @param null|int $store_id
	 *
	 * @return array Key status: sent (with key result), failed or stopped (refused for the rate limit too many times).
	 */
	protected function sendBatch($batch, $store_id = null) {
		$attempt = 0;
		while (true) {
			$wait = $this->getRateLimitWait($store_id);
			if ($wait > 0) {
				$this->logger->notice(sprintf('Rate limit of remarketing.saveOrders reached: waiting %d seconds', $wait));
				$this->waitSeconds($wait);
			}
			$this->recordRateLimitCall($store_id);

			try {
				$context = new \Newsman\Service\Context\Remarketing\SaveOrders();
				$context->setStoreId($store_id)
					->setListId($this->config->getListId($store_id))
					->setOrders($batch);

				$export = new \Newsman\Service\Remarketing\SaveOrders($this->registry);

				return array(
					'status' => 'sent',
					'result' => $export->execute($context),
				);
			} catch (\Exception $e) {
				if (self::RATE_LIMIT_API_ERROR_CODE !== (int)$e->getCode()) {
					$this->logger->logException($e);
					return array('status' => 'failed');
				}

				$this->blockRateLimit($store_id);
				++$attempt;
				if ($attempt >= self::RATE_LIMIT_MAX_ATTEMPTS) {
					$this->logger->error(sprintf('remarketing.saveOrders was refused by the rate limit of NewsMAN too many times: %d orders were not sent', count($batch)));
					return array('status' => 'stopped');
				}
			}
		}
	}

	/**
	 * Seconds to wait before the next call to remarketing.saveOrders
	 *
	 * @param null|int $store_id
	 *
	 * @return int
	 */
	public function getRateLimitWait($store_id = null) {
		$state = $this->getRateLimitState($store_id);
		$now = time();
		if (!empty($state['blocked_until']) && $state['blocked_until'] > $now) {
			return (int)$state['blocked_until'] - $now;
		}

		$calls = $this->getRecentCalls($state);
		if (count($calls) < self::RATE_LIMIT_CALLS) {
			return 0;
		}
		sort($calls);
		$oldest = $calls[count($calls) - self::RATE_LIMIT_CALLS];

		return max(1, (int)$oldest + self::RATE_LIMIT_SECONDS - $now);
	}

	/**
	 * Wait, with time added to the PHP time limit
	 *
	 * @param int $seconds
	 *
	 * @return void
	 */
	protected function waitSeconds($seconds) {
		if (function_exists('ignore_user_abort')) {
			ignore_user_abort(true);
		}
		if (function_exists('set_time_limit')) {
			@set_time_limit((int)$seconds + 300);
		}
		sleep((int)$seconds);
	}

	/**
	 * Remember a call to remarketing.saveOrders
	 *
	 * @param null|int $store_id
	 *
	 * @return void
	 */
	protected function recordRateLimitCall($store_id = null) {
		$state = $this->getRateLimitState($store_id);
		$state['calls'] = $this->getRecentCalls($state);
		$state['calls'][] = time();
		$this->saveRateLimitState($state, $store_id);
	}

	/**
	 * After a refusal for the rate limit, no call is made for a whole window
	 *
	 * @param null|int $store_id
	 *
	 * @return void
	 */
	protected function blockRateLimit($store_id = null) {
		$state = $this->getRateLimitState($store_id);
		$state['blocked_until'] = time() + self::RATE_LIMIT_SECONDS;
		$this->saveRateLimitState($state, $store_id);
	}

	/**
	 * Calls of the current window
	 *
	 * @param array $state
	 *
	 * @return array
	 */
	protected function getRecentCalls($state) {
		$since = time() - self::RATE_LIMIT_SECONDS;
		$calls = array();
		if (!empty($state['calls']) && is_array($state['calls'])) {
			foreach ($state['calls'] as $call) {
				if ((int)$call > $since) {
					$calls[] = (int)$call;
				}
			}
		}
		return $calls;
	}

	/**
	 * Rate limit state of the NewsMAN account of the store, shared by the exports of all stores of that account
	 *
	 * @param null|int $store_id
	 *
	 * @return array
	 */
	protected function getRateLimitState($store_id = null) {
		$state = $this->registry->get('cache')->get($this->getRateLimitKey($store_id));
		return is_array($state) ? $state : array();
	}

	/**
	 * Save the rate limit state
	 *
	 * @param array    $state
	 * @param null|int $store_id
	 *
	 * @return void
	 */
	protected function saveRateLimitState($state, $store_id = null) {
		$this->registry->get('cache')->set($this->getRateLimitKey($store_id), $state);
	}

	/**
	 * Cache key of the rate limit of the NewsMAN account of the store
	 *
	 * @param null|int $store_id
	 *
	 * @return string
	 */
	protected function getRateLimitKey($store_id = null) {
		return 'newsman_save_orders_calls_' . substr(md5((string)$this->config->getUserId($store_id)), 0, 12);
	}

	/**
	 * Orders read from the database at a time
	 *
	 * @return int
	 */
	public function getReadPageSize() {
		return self::READ_PAGE_SIZE;
	}

	/**
	 * Get allowed request parameters
	 *
	 * @return array
	 */
	public function getWhereParametersMapping() {
		$return = array(
			'created_at'  => array(
				'field' => 'o.date_added',
				'quote' => true,
				'type'  => 'string'
			),
			'modified_at' => array(
				'field' => 'o.date_modified',
				'quote' => true,
				'type'  => 'string'
			),
			'order_id'    => array(
				'field' => 'o.order_id',
				'quote' => false,
				'type'  => 'int'
			),
			'order_ids'   => array(
				'field'       => 'o.order_id',
				'quote'       => false,
				'multiple'    => true,
				'force_array' => true,
				'type'        => 'int'
			)
		);

		return array_merge(parent::getWhereParametersMapping(), $return);
	}

	/**
	 * Get allowed sort fields
	 *
	 * @return array
	 */
	public function getAllowedSortFields() {
		return array_merge(
			parent::getAllowedSortFields(),
			array(
				'created_at'  => 'o.date_added',
				'modified_at' => 'o.date_modified',
				'order_id'    => 'o.order_id'
			)
		);
	}

	/**
	 * Process order
	 *
	 * @param array    $order Order data.
	 * @param null|int $store_id
	 *
	 * @return array
	 */
	public function processOrder($order, $store_id = null) {
		$order_id = $order['order_id'];
		$products = $this->getOrderProducts($order_id);
		$totals = $this->getOrderTotals($order_id);

		$order_data = $this->order_mapper->toArray($order, $products, $totals);
		$row = $order_data['details'];
		$row['products'] = $order_data['products'];

		return $row;
	}

	/**
	 * Get order products
	 *
	 * @param int $order_id
	 *
	 * @return array
	 */
	protected function getOrderProducts($order_id) {
		/** @var \stdClass $query */
		$query = $this->registry->get('db')->query("SELECT * FROM " . DB_PREFIX . "order_product WHERE order_id = '" . (int)$order_id . "'");

		return $query->rows;
	}

	/**
	 * Get order totals
	 *
	 * @param int $order_id
	 *
	 * @return array
	 */
	protected function getOrderTotals($order_id) {
		/** @var \stdClass $query */
		$query = $this->registry->get('db')->query("SELECT * FROM " . DB_PREFIX . "order_total WHERE order_id = '" . (int)$order_id . "' ORDER BY sort_order ASC");

		return $query->rows;
	}

	/**
	 * Get count orders
	 *
	 * @param array    $params
	 * @param null|int $store_id
	 *
	 * @return int
	 */
	public function getCountOrders($params = array(), $store_id = null) {
		return $this->getOrders($params, $store_id, true);
	}

	/**
	 * Get batch size
	 *
	 * @return int
	 */
	public function getBatchSize() {
		return self::BATCH_SIZE;
	}
}
