<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Subscription;
use PHPUnit\Framework\TestCase;

/** Real internal REST dispatch; cookie authentication is covered separately. */
final class MutationContractTest extends TestCase
{
    private function request(ContractFixture $fixture, string $path, array $body = [], string $method = 'POST'): \WP_REST_Response
    {
        CustomerResource::resetCurrentCustomerRuntimeCache();
        wp_set_current_user($fixture->userId);
        $request = new \WP_REST_Request($method, '/fluent-cart/v2/' . $path);
        $request->set_body_params($body);
        return rest_do_request($request);
    }

    private function isolated(callable $test): void
    {
        $guard = new MutationGuard();
        $fixture = null;
        $failure = null;
        try {
            $fixture = new ContractFixture(managedTransaction: true);
            $test($fixture, $guard);
            self::assertSame([], $guard->blocked);
        } catch (\Throwable $error) {
            $failure = $error;
        } finally {
            try {
                $fixture?->cleanup();
            } finally {
                $guard->restore();
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    public function testProfileWritesNamesButNeverEitherEmailAndValidationDoesNotMutate(): void
    {
        $this->isolated(function (ContractFixture $fixture): void {
            $customer = Customer::query()->where('user_id', $fixture->userId)->firstOrFail();
            $email = $customer->email;
            $wpEmail = get_userdata($fixture->userId)->user_email;
            $storedProfile = static function () use ($customer, $fixture): array {
                $fresh = $customer->fresh();
                clean_user_cache($fixture->userId);
                return [$fresh->first_name, $fresh->last_name, $fresh->email,
                    get_user_meta($fixture->userId, 'first_name', true),
                    get_user_meta($fixture->userId, 'last_name', true), get_userdata($fixture->userId)->user_email];
            };
            $response = $this->request($fixture, 'customer-profile/update', [
                'first_name' => 'Updated', 'last_name' => 'Synthetic', 'email' => 'different@example.invalid',
            ]);
            self::assertSame(200, $response->get_status());
            self::assertSame(['Updated', 'Synthetic', $email, 'Updated', 'Synthetic', $wpEmail], $storedProfile());
            CustomerResource::resetCurrentCustomerRuntimeCache();
            $fresh = (new \FChubCustomerPortal\FluentCart\PortalApi(new \FChubCustomerPortal\FluentCart\WpRestTransport()))->profile();
            self::assertSame('Updated', $fresh->firstName);
            self::assertSame('Synthetic', $fresh->lastName);
            foreach (['invalid', ''] as $invalidEmail) {
                $before = $storedProfile();
                $rejected = $this->request($fixture, 'customer-profile/update', [
                    'first_name' => 'Rejected', 'last_name' => 'Rejected Last', 'email' => $invalidEmail,
                ]);
                self::assertSame(422, $rejected->get_status());
                self::assertArrayHasKey('email', $rejected->get_data());
                self::assertSame($before, $storedProfile());
            }
        });
    }

    public function testManualPauseResumeAndCancelEnforceSequentialStateAndOwnership(): void
    {
        $this->isolated(function (ContractFixture $fixture, MutationGuard $guard): void {
            $renewal = $fixture->pendingRenewal();
            $path = 'customer-profile/subscriptions/' . $fixture->subscriptionUuid;
            $subscription = Subscription::query()->where('uuid', $fixture->subscriptionUuid)->firstOrFail();
            self::assertSame('manual', $subscription->collection_method);
            self::assertSame('', $subscription->vendor_subscription_id);
            self::assertSame(200, $this->request($fixture, $path . '/pause')->get_status());
            self::assertSame('paused', $subscription->fresh()->status);
            self::assertSame('canceled', \FluentCart\App\Models\Order::query()->findOrFail($renewal)->status);
            self::assertSame('failed', \FluentCart\App\Models\Order::query()->findOrFail($renewal)->payment_status);
            self::assertSame('failed', \FluentCart\App\Models\OrderTransaction::query()->where('order_id', $renewal)->firstOrFail()->status);
            self::assertSame(422, $this->request($fixture, $path . '/pause')->get_status());
            self::assertSame(200, $this->request($fixture, $path . '/resume')->get_status());
            self::assertSame('active', $subscription->fresh()->status);
            self::assertSame(422, $this->request($fixture, $path . '/resume')->get_status());
            self::assertSame(200, $this->request($fixture, $path . '/cancel-auto-renew')->get_status());
            self::assertSame('canceled', $subscription->fresh()->status);
            self::assertSame(422, $this->request($fixture, $path . '/cancel-auto-renew')->get_status());
            foreach (['paused', 'resumed', 'canceled'] as $event) {
                self::assertCount(1, $guard->events['fluent_cart/subscription_' . $event]);
            }
            self::assertSame(422, $this->request($fixture,
                'customer-profile/subscriptions/' . $fixture->foreignSubscriptionUuid . '/pause')->get_status());
            self::assertSame('active', Subscription::query()->where('uuid', $fixture->foreignSubscriptionUuid)->firstOrFail()->status);
            self::assertSame(422, $this->request($fixture, 'customer-profile/subscriptions/missing-synthetic/pause')->get_status());
            self::assertSame(404, $this->request($fixture, $path . '/pause', [], 'GET')->get_status());
        });
    }
    public function testAddressCrudPrimaryOwnershipAndHistoricalOrderRemainIndependent(): void
    {
        $this->isolated(function (ContractFixture $fixture): void {
            global $wpdb;
            $customer = Customer::query()->where('user_id', $fixture->userId)->firstOrFail();
            $history = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}fct_order_addresses WHERE order_id = (SELECT id FROM {$wpdb->prefix}fct_orders WHERE uuid = %s)",
                $fixture->orderUuid
            ), ARRAY_A);
            foreach (['billing', 'shipping'] as $type) {
                $body = ['type' => $type, 'label' => 'Synthetic', 'name' => 'Synthetic Address',
                    'email' => $customer->email, 'address_1' => '12 Fixture Street', 'address_2' => '',
                    'city' => 'London', 'state' => '', 'postcode' => 'SW1A 1AA', 'country' => 'GB',
                    'phone' => '', 'company_name' => 'Synthetic Ltd', 'vat_number' => 'GB123', 'legal_registration_id' => 'SYN123'];
                $created = $this->request($fixture, 'customer-profile/create-address', $body);
                self::assertSame(200, $created->get_status());
                $address = \FluentCart\App\Models\CustomerAddresses::query()->where('customer_id', $customer->id)
                    ->where('label', 'Synthetic')->where('type', $type)->firstOrFail();
                $address->meta = ['sentinel' => 'preserve'];
                $address->save();
                $oldPrimary = \FluentCart\App\Models\CustomerAddresses::query()->where('customer_id', $customer->id)
                    ->where('type', $type)->where('is_primary', 1)->firstOrFail();
                self::assertSame(200, $this->request($fixture, 'customer-profile/edit-address',
                    ['id' => $address->id, 'address_1' => '34 Updated Street'] + $body)->get_status());
                self::assertSame('34 Updated Street', $address->fresh()->address_1);
                self::assertSame('preserve', $address->fresh()->meta['sentinel']);
                self::assertSame('', $address->fresh()->address_2 ?? '');
                foreach (['company_name' => 'isCompanyNameEnabled', 'vat_number' => 'isVatNumberEnabled',
                    'legal_registration_id' => 'isLegalRegistrationIdEnabled'] as $field => $enabled) {
                    $schema = \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::class;
                    self::assertSame($type === 'billing' && $schema::$enabled() ? $body[$field] : '', $address->fresh()->$field);
                }
                self::assertSame(422, $this->request($fixture, 'customer-profile/create-address',
                    ['postcode' => '', 'name' => ''] + $body)->get_status());
                self::assertSame(422, $this->request($fixture, 'customer-profile/delete-address', ['addressId' => $oldPrimary->id])->get_status());
                self::assertSame(200, $this->request($fixture, 'customer-profile/make-primary-address',
                    ['addressId' => $address->id, 'type' => $address->type])->get_status());
                self::assertSame(1, (int) $address->fresh()->is_primary);
                self::assertSame(0, (int) $oldPrimary->fresh()->is_primary);
                self::assertSame(200, $this->request($fixture, 'customer-profile/delete-address', ['addressId' => $oldPrimary->id])->get_status());
                $foreign = clone $fixture;
                $foreign->userId = $fixture->foreignUserId;
                self::assertSame(422, $this->request($foreign, 'customer-profile/delete-address', ['addressId' => $address->id])->get_status());
                self::assertNotNull($address->fresh());
                self::assertSame(422, $this->request($foreign, 'customer-profile/edit-address', ['id' => $address->id] + $body)->get_status());
                self::assertSame(422, $this->request($foreign, 'customer-profile/make-primary-address', ['addressId' => $address->id, 'type' => $address->type])->get_status());
                self::assertSame('34 Updated Street', $address->fresh()->address_1);
                self::assertSame(1, (int) $address->fresh()->is_primary);
                self::assertSame(404, $this->request($fixture, 'customer-profile/delete-address', ['addressId' => PHP_INT_MAX])->get_status());
            }
            self::assertSame($history, $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}fct_order_addresses WHERE order_id = (SELECT id FROM {$wpdb->prefix}fct_orders WHERE uuid = %s)",
                $fixture->orderUuid
            ), ARRAY_A));
        });
    }

    public function testEarlyUrlGenerationNeverNavigatesAndRejectsIneligibleStates(): void
    {
        $this->isolated(function (ContractFixture $fixture): void {
            self::assertTrue(\FluentCart\App\Modules\Subscriptions\Services\EarlyPaymentFeature::isEnabled(),
                'Installed Pro early-payment authority must already be enabled.');
            $path = 'customer-profile/subscriptions/' . $fixture->subscriptionUuid . '/initiate-early-payment';
            $result = $this->request($fixture, $path);
            self::assertSame(200, $result->get_status());
            self::assertSame(add_query_arg(['fluent-cart' => 'early-installment-payment',
                'subscription_hash' => $fixture->subscriptionUuid], home_url('/')), $result->get_data()['checkout_url']);
            add_filter('fluent_cart/subscription/early_payment_enabled', '__return_false');
            self::assertSame(422, $this->request($fixture, $path)->get_status());
            remove_filter('fluent_cart/subscription/early_payment_enabled', '__return_false');
            $subscription = Subscription::query()->where('uuid', $fixture->subscriptionUuid)->firstOrFail();
            foreach ([['bill_times' => 0], ['bill_times' => 1], ['bill_times' => 3, 'status' => 'completed'], ['status' => 'canceled']] as $changes) {
                Subscription::query()->where('id', $subscription->id)->update($changes);
                self::assertSame(422, $this->request($fixture, $path)->get_status());
            }
        });
    }

    public function testCleanupStillReleasesRealMutationAfterAnAssertionFailure(): void
    {
        global $wpdb, $wp_filter, $wp_current_filter, $wp_filters;
        $currentFilters = $wp_current_filter;
        $filterCounts = $wp_filters;
        $hooks = array_keys($wp_filter);
        $user = get_current_user_id();
        $uuid = '';
        try {
            $this->isolated(function (ContractFixture $fixture) use (&$uuid): void {
                $uuid = $fixture->subscriptionUuid;
                self::assertSame(200, $this->request($fixture, 'customer-profile/subscriptions/' . $uuid . '/pause')->get_status());
                self::fail('Deliberate failure after a real mutation.');
            });
            self::fail('The deliberate assertion must propagate after cleanup.');
        } catch (\PHPUnit\Framework\AssertionFailedError $error) {
            self::assertSame('Deliberate failure after a real mutation.', $error->getMessage());
        }
        self::assertSame($currentFilters, $wp_current_filter);
        self::assertSame($filterCounts, $wp_filters);
        self::assertNull(Subscription::query()->where('uuid', $uuid)->first());
        self::assertSame('0', (string) $wpdb->get_var('SELECT @@in_transaction'));
        self::assertSame(0, (new Subscription())->getConnection()->transactionLevel());
        self::assertSame($user, get_current_user_id());
        self::assertSame($hooks, array_keys($wp_filter));
    }

    public function testOverdueResumeAndSeparateCancelVoidTheirOwnPendingInvoices(): void
    {
        $this->isolated(function (ContractFixture $fixture, MutationGuard $guard): void {
            $subscription = Subscription::query()->where('uuid', $fixture->subscriptionUuid)->firstOrFail();
            Subscription::query()->where('id', $subscription->id)->update(['status' => 'paused', 'next_billing_date' => '2020-01-01 00:00:00']);
            $path = 'customer-profile/subscriptions/' . $fixture->subscriptionUuid;
            self::assertSame(200, $this->request($fixture, $path . '/resume')->get_status());
            self::assertSame('past_due', $subscription->fresh()->status);
            $renewal = $fixture->pendingRenewal();
            $activity = \FluentCart\App\Models\Activity::query()->where('module_type', Subscription::class)
                ->where('module_id', $subscription->id)->where('user_id', $fixture->userId);
            $baseline = (clone $activity)->pluck('id')->all();
            $note = __('Cancelled by Customer from customer portal', 'fluent-cart');
            self::assertSame(200, $this->request($fixture, $path . '/cancel-auto-renew')->get_status());
            $cancellation = (clone $activity)->whereNotIn('id', $baseline)->get();
            self::assertCount(1, $cancellation);
            self::assertSame(__('Subscription Canceled', 'fluent-cart'), $cancellation[0]->title);
            self::assertSame(sprintf(__('Subscription canceled. Reason: %s', 'fluent-cart'), $note), $cancellation[0]->content);
            self::assertSame($note, \FluentCart\App\Models\Order::query()->findOrFail($subscription->parent_order_id)->note);
            self::assertCount(1, $guard->events['fluent_cart/subscription_canceled']);
            $activityAfter = (clone $activity)->pluck('id')->all();
            self::assertSame(422, $this->request($fixture, $path . '/cancel-auto-renew')->get_status());
            self::assertSame($activityAfter, (clone $activity)->pluck('id')->all());
            self::assertCount(1, $guard->events['fluent_cart/subscription_canceled']);
            self::assertSame($note, \FluentCart\App\Models\Order::query()->findOrFail($subscription->parent_order_id)->note);
            self::assertSame('canceled', $subscription->fresh()->status);
            self::assertSame('cancelled_by_customer', $subscription->fresh()->config['cancellation_reason']);
            self::assertSame('canceled', \FluentCart\App\Models\Order::query()->findOrFail($renewal)->status);
            self::assertSame('failed', \FluentCart\App\Models\Order::query()->findOrFail($renewal)->payment_status);
            self::assertSame('failed', \FluentCart\App\Models\OrderTransaction::query()->where('order_id', $renewal)->firstOrFail()->status);
        });
    }

    public function testLoggedOutAndUnverifiedPoliciesDenyWritesWithoutChangingState(): void
    {
        $this->isolated(function (ContractFixture $fixture): void {
            $request = new \WP_REST_Request('POST', '/fluent-cart/v2/customer-profile/subscriptions/' . $fixture->subscriptionUuid . '/pause');
            wp_set_current_user(0);
            CustomerResource::resetCurrentCustomerRuntimeCache();
            self::assertSame(401, rest_do_request($request)->get_status());
            $fixture->markEmailUnverified();
            self::assertSame(403, $this->request($fixture,
                'customer-profile/subscriptions/' . $fixture->subscriptionUuid . '/pause')->get_status());
            self::assertSame('active', Subscription::query()->where('uuid', $fixture->subscriptionUuid)->firstOrFail()->status);
        });
    }

    public function testLastNonPrimaryAddressCannotBeDeleted(): void
    {
        $this->isolated(function (ContractFixture $fixture): void {
            $customer = Customer::query()->where('user_id', $fixture->userId)->firstOrFail();
            $addresses = \FluentCart\App\Models\CustomerAddresses::query()->where('customer_id', $customer->id);
            $address = $addresses->firstOrFail();
            \FluentCart\App\Models\CustomerAddresses::query()->where('customer_id', $customer->id)->where('id', '!=', $address->id)->delete();
            $address->is_primary = 0;
            $address->save();
            $response = $this->request($fixture, 'customer-profile/delete-address', ['addressId' => $address->id]);
            self::assertSame(422, $response->get_status());
            self::assertSame(__('At least one address must remain. Address deletion failed!', 'fluent-cart'), $response->get_data()['message']);
            self::assertNotNull($address->fresh());
        });
    }

    public function testFailedStateRestoreAssertionCannotSkipCleanup(): void
    {
        global $wpdb, $wp_current_filter, $wp_filters;
        $currentFilters = $wp_current_filter;
        $filterCounts = $wp_filters;
        $uuid = '';
        try {
            $this->isolated(function (ContractFixture $fixture) use (&$uuid): void {
                $uuid = $fixture->subscriptionUuid;
                self::assertSame(200, $this->request($fixture, 'customer-profile/subscriptions/' . $uuid . '/pause')->get_status());
                self::assertSame(0, get_current_user_id(), 'Deliberate state-restore check before cleanup.');
            });
            self::fail('The state-restore assertion must fail.');
        } catch (\PHPUnit\Framework\AssertionFailedError $error) {
            self::assertStringContainsString('Deliberate state-restore check before cleanup.', $error->getMessage());
        }
        self::assertSame($currentFilters, $wp_current_filter);
        self::assertSame($filterCounts, $wp_filters);
        self::assertNull(Subscription::query()->where('uuid', $uuid)->first());
        self::assertSame('0', (string) $wpdb->get_var('SELECT @@in_transaction'));
        self::assertSame(0, (new Subscription())->getConnection()->transactionLevel());
    }

}
