@paying_with_stripe_checkout_session_during_checkout @stripe_checkout_session_lifecycle @stripe_checkout_session_concurrency
Feature: Concurrent captures of the same Stripe Checkout payment
  In order to record the payment of my order
  As a customer submitting overlapping payment requests
  I want overlapping captures to reuse the same Checkout Session

  Background:
    Given the store operates on a single channel in "United States"
    And there is a user "john@example.com" identified by "password123"
    And the store has a payment method "Stripe" with a code "stripe" and Stripe Checkout Session payment gateway without using authorize
    And the store has a product "PHP T-Shirt" priced at "€19.99"
    And the store ships everywhere for free
    And I am logged in as "john@example.com"
    And I added product "PHP T-Shirt" to the cart
    And I have proceeded selecting "Stripe" payment method

  @ui @no-api
  Scenario Outline: Reusing a checkout session across overlapping captures without PHP session locking
    Given Stripe creates the PaymentIntent "<creation>"
    When I confirm my order with two overlapping captures and no session lock
    Then Stripe should have created only session "cs_A" for the order payment
    When I complete Stripe session "cs_A" and deliver its signed webhook without returning to the shop
    Then the payment for Stripe session "cs_A" should be completed and the order paid

    Examples:
      | creation                      |
      | when the payment is confirmed |
      | when the session is created   |

  @ui @no-api
  Scenario Outline: Synchronizing a delayed capture response after the webhook has completed payment
    Given Stripe creates the PaymentIntent "<creation>"
    When the second capture reaches Checkout while the first response is delayed
    And I complete Stripe session "cs_A" and deliver its signed webhook without returning to the shop
    Then the payment for Stripe session "cs_A" should be completed and the order paid
    When the first capture resumes after the webhook
    Then the payment for Stripe session "cs_A" should be completed and the order paid
    When I follow the first capture's return URL
    And I return to the shop using Stripe session "cs_A" success URL
    Then the payment for Stripe session "cs_A" should be completed and the order paid

    Examples:
      | creation                      |
      | when the payment is confirmed |
      | when the session is created   |

  @ui @no-api
  Scenario: Reusing a checkout session when PHP serializes duplicate captures
    Given Stripe creates the PaymentIntent "when the session is created"
    When I confirm my order with duplicate captures and a native file session lock
    Then Stripe should have created only session "cs_A" for the order payment

  @ui @no-api
  Scenario: Retrying a definitively rejected Checkout creation
    Given Stripe creates the PaymentIntent "when the session is created"
    When I retry the same capture after Stripe rejects the Checkout parameters
    Then Stripe should have created only session "cs_A" for the order payment

  @ui @no-api
  Scenario: Replaying creation after the original Checkout Session expires
    Given Stripe creates the PaymentIntent "when the session is created"
    When I retry my capture after losing the response and Stripe session "cs_A" expires
    Then the payment for Stripe session "cs_A" should have state "cancelled"

  @ui @no-api
  Scenario: Paying for the first time with a payment created three days ago
    Given Stripe creates the PaymentIntent "when the session is created"
    When I pay an order whose payment was created three days ago
    Then Stripe should have created only session "cs_A" for the order payment
    When I complete Stripe session "cs_A" and deliver its signed webhook without returning to the shop
    And I return to the shop using Stripe session "cs_A" success URL
    Then the payment for Stripe session "cs_A" should be completed and the order paid

  @ui @no-api
  Scenario: Using a capture token for a cancelled payment
    Given Stripe creates the PaymentIntent "when the session is created"
    When I use a capture token after its payment was cancelled
