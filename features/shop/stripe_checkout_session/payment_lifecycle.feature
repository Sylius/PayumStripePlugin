@paying_with_stripe_checkout_session_during_checkout @stripe_checkout_session_lifecycle
Feature: Retrying a Stripe Checkout payment through the shop
  In order to pay after returning from Stripe
  As a customer
  I want each Checkout Session to remain associated with its own payment

  Background:
    Given the store operates on a single channel in "United States"
    And there is a user "john@example.com" identified by "password123"
    And the store has a product "PHP T-Shirt" priced at "€19.99"
    And the store ships everywhere for free
    And I am logged in as "john@example.com"

  @ui @no-api
  Scenario Outline: Cancelling the first session and paying the next session by webhook
    Given the store has a payment method "Stripe" with a code "stripe" and Stripe Checkout Session payment gateway without using authorize
    And Stripe creates the PaymentIntent "<creationTime>"
    And I added product "PHP T-Shirt" to the cart
    And I have proceeded selecting "Stripe" payment method
    When I confirm my order
    Then Stripe session "cs_A" should reference the current order payment
    When I return to the shop using Stripe session "cs_A" cancellation URL
    Then Stripe session "cs_A" should be expired
    And the payment for Stripe session "cs_A" should have state "<previousPaymentState>"
    When I try to pay with "Stripe" payment method
    Then Stripe session "cs_B" should reference a new payment for the same order as "cs_A"
    And Stripe session "cs_A" should have expired before session "cs_B" was created
    When I complete Stripe session "cs_B" and deliver its signed webhook without returning to the shop
    Then the payment for Stripe session "cs_B" should be completed and the order paid
    And the payment for Stripe session "cs_A" should have state "<previousPaymentState>"

    Examples:
      | creationTime                  | previousPaymentState |
      | when the session is created   | cancelled            |
      | when the payment is confirmed | failed               |

  @ui @no-api
  Scenario: Reopening an unpaid order whose session already has a PaymentIntent
    Given the store has a payment method "Stripe" with a code "stripe" and Stripe Checkout Session payment gateway without using authorize
    And Stripe creates the PaymentIntent "when the session is created"
    And I added product "PHP T-Shirt" to the cart
    And I have proceeded selecting "Stripe" payment method
    When I confirm my order
    Then Stripe session "cs_A" should reference the current order payment
    When I reopen the shop payment page without following the Stripe cancellation URL
    And I try to pay with "Stripe" payment method
    Then Stripe should still have only session "cs_A" for the same payment
    And Stripe session "cs_A" should have status "open"
    And the payment for Stripe session "cs_A" should have state "new"

  @ui @no-api
  Scenario Outline: Resuming an open Checkout Session after a payment interruption
    Given the store has a payment method "Stripe" with a code "stripe" and Stripe Checkout Session payment gateway without using authorize
    And Stripe creates the PaymentIntent "when the session is created"
    And I added product "PHP T-Shirt" to the cart
    And I have proceeded selecting "Stripe" payment method
    When I confirm my order
    Then Stripe session "cs_A" should reference the current order payment
    When Stripe reports "<interruption>" for session "cs_A"
    And I reopen the shop payment page without following the Stripe cancellation URL
    And I try to pay with "Stripe" payment method
    Then Stripe should still have only session "cs_A" for the same payment
    And Stripe session "cs_A" should have status "open"
    And the payment for Stripe session "cs_A" should have state "new"

    Examples:
      | interruption                     |
      | card declined                    |
      | customer authentication required |

  @ui @no-api
  Scenario: Replaying an authorization leaves capture to the administrator
    Given the store has a payment method "Stripe" with a code "stripe" and Stripe Checkout Session payment gateway using authorize
    And Stripe creates the PaymentIntent "when the session is created"
    And I added product "PHP T-Shirt" to the cart
    And I have proceeded selecting "Stripe" payment method
    When I confirm my order
    Then Stripe session "cs_A" should reference the current order payment
    When I complete Stripe session "cs_A" and deliver its signed webhook without returning to the shop
    Then the payment for Stripe session "cs_A" should have state "authorized"
    When I submit another Payum authorization for Stripe session "cs_A"
    Then the payment for Stripe session "cs_A" should have state "authorized"
    And Stripe session "cs_A" should still await manual capture
