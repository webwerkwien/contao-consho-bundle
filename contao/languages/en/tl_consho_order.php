<?php declare(strict_types=1);

$GLOBALS['TL_LANG']['tl_consho_order']['orderNumber'] = ['Order number', 'Issued on creation. Gaps are allowed here.'];
$GLOBALS['TL_LANG']['tl_consho_order']['orderStatus'] = ['Status', 'The only maintained state. Payment and delivery follow from the records themselves.'];
$GLOBALS['TL_LANG']['tl_consho_order']['shop'] = ['Shop', 'Which shop configuration this order belongs to.'];
$GLOBALS['TL_LANG']['tl_consho_order']['createdAt'] = ['Ordered on', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['language'] = ['Language', 'The language the order was placed in. Taken from the start page and never changed — not even when the mail is resent years later.'];
$GLOBALS['TL_LANG']['tl_consho_order']['member'] = ['Member', '"Guest" for a guest order — the customer data is still complete here.'];

$GLOBALS['TL_LANG']['tl_consho_order']['firstname'] = ['First name', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['lastname'] = ['Last name', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['email'] = ['Email', 'Correct a wrong address in the list of orders with "Correct email".'];
$GLOBALS['TL_LANG']['tl_consho_order']['phone'] = ['Phone', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['company'] = ['Company', ''];

$GLOBALS['TL_LANG']['tl_consho_order']['billingStreet'] = ['Street and number', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['billingPostal'] = ['Postal code', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['billingCity'] = ['City', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['billingState'] = ['State', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['billingCountry'] = ['Country', 'The country cannot be changed, because the tax depends on it. If the customer chose the wrong country, cancel the order and have them order again.'];

$GLOBALS['TL_LANG']['tl_consho_order']['shippingCompany'] = ['Company', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['shippingFirstname'] = ['First name', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['shippingLastname'] = ['Last name', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['shippingStreet'] = ['Street and number', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['shippingPostal'] = ['Postal code', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['shippingCity'] = ['City', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['shippingState'] = ['State', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['shippingPhone'] = ['Phone for the carrier', 'Only stored when the chosen shipping method needs it.'];
$GLOBALS['TL_LANG']['tl_consho_order']['shippingCountry'] = ['Country', 'The country cannot be changed, because tax and shipping costs depend on it. If the customer chose the wrong country, cancel the order and have them order again.'];

$GLOBALS['TL_LANG']['tl_consho_order']['vatId'] = ['VAT ID', 'As given for this order.'];
$GLOBALS['TL_LANG']['tl_consho_order']['vatIdStatus'] = ['Check result', 'The state at the time of the order — not today\'s.'];
$GLOBALS['TL_LANG']['tl_consho_order']['vatIdRequestIdentifier'] = ['VIES consultation number', 'Evidence of the query for a tax audit.'];
$GLOBALS['TL_LANG']['tl_consho_order']['vatIdName'] = ['Name at VIES', 'The name VIES returned for the VAT ID, where the member state gives one out. Compare it with the billing address: VIES confirms that a number exists, not that it belongs to the buyer.'];

$GLOBALS['TL_LANG']['tl_consho_order']['currency'] = ['Currency', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['netTotal'] = ['Net total', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['taxTotal'] = ['Tax', ''];
$GLOBALS['TL_LANG']['tl_consho_order']['grandTotal'] = ['Grand total', ''];

$GLOBALS['TL_LANG']['tl_consho_order']['shippingMethodTitle'] = ['Shipping method', 'What it was called at the time of the order.'];
$GLOBALS['TL_LANG']['tl_consho_order']['paymentInstructions'] = ['Payment instructions', 'As shown to the customer at the purchase, in the language of the order.'];
$GLOBALS['TL_LANG']['tl_consho_order']['paymentMethodTitle'] = ['Payment method', 'What it was called at the time of the order.'];
$GLOBALS['TL_LANG']['tl_consho_order']['termsAcceptedAt'] = ['Terms accepted', 'When the customer ticked the box. The wording they ticked it for is under "Legal texts".'];
$GLOBALS['TL_LANG']['tl_consho_order']['minimumAge'] = ['Minimum age', 'The limit that applied to this order. Stored because a limit can change.'];
$GLOBALS['TL_LANG']['tl_consho_order']['dateOfBirth'] = ['Date of birth', 'Kept as evidence for an age-restricted order, on the order rather than on the basket.'];

$GLOBALS['TL_LANG']['tl_consho_order']['order_legend'] = 'Order';
$GLOBALS['TL_LANG']['tl_consho_order']['customer_legend'] = 'Customer';
$GLOBALS['TL_LANG']['tl_consho_order']['billing_legend'] = 'Billing address';
$GLOBALS['TL_LANG']['tl_consho_order']['shipping_legend'] = 'Delivery address';
$GLOBALS['TL_LANG']['tl_consho_order']['method_legend'] = 'Shipping and payment';
$GLOBALS['TL_LANG']['tl_consho_order']['consent_legend'] = 'Consent and age';
$GLOBALS['TL_LANG']['tl_consho_order']['tax_legend'] = 'VAT';
$GLOBALS['TL_LANG']['tl_consho_order']['total_legend'] = 'Totals';

$GLOBALS['TL_LANG']['tl_consho_order']['items'] = ['Items', 'Edit the items of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['documents'] = ['Documents', 'Documents of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['legal'] =['Legal texts', 'Legal texts of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['withdrawals'] = ['Withdrawals', 'Withdrawals of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['complaints'] = ['Complaints', 'Complaints of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['complaintsNone'] = 'No complaint yet — record one here';
$GLOBALS['TL_LANG']['tl_consho_order']['complaintsNoneLocked'] = 'Complaints: none for this order (recording one needs the permission "After-sales")';
$GLOBALS['TL_LANG']['tl_consho_order']['withdrawalsNone'] = 'No withdrawal yet — record one here';
$GLOBALS['TL_LANG']['tl_consho_order']['withdrawalsNoneLocked'] = 'Withdrawals: none for this order (recording one needs the permission "After-sales")';
$GLOBALS['TL_LANG']['tl_consho_order']['withdrawalsNoneClosed'] = 'Withdrawals: none for this order';
$GLOBALS['TL_LANG']['tl_consho_order']['payments'] = ['Payments', 'Edit the payments of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['deliveries'] = ['Deliveries', 'Edit the deliveries of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['edit'] = ['Edit', 'Edit order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['show'] = ['Details', 'Show details of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['resendConfirmation'] = ['Resend confirmation', 'Send the order confirmation of order ID %s to the customer again'];
$GLOBALS['TL_LANG']['tl_consho_order']['resendSent'] = 'The confirmation of order %s was sent to %s again.';
$GLOBALS['TL_LANG']['tl_consho_order']['resendFailed'] = 'The confirmation of order %s could not be sent. The reason is in the system log.';

// E8: move the payment term
$GLOBALS['TL_LANG']['tl_consho_order']['deferPayment'] = ['Move payment term', 'Move the payment term of order ID %s to a later day'];
$GLOBALS['TL_LANG']['tl_consho_order']['followUps'] = ['Follow-ups', 'Chargebacks and refunds the payment provider reported later for order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['moneyFlows'] = ['Money flows', 'Balance and all money movements of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['followUpPage'] = [
    'back' => 'Back',
    'legend' => 'Follow-ups',
    'none' => 'The payment provider reported nothing further for this order.',
    'kinds' => ['chargeback' => 'Chargeback', 'refund' => 'Refund at the payment provider'],
    'states' => [
        'standing' => 'charged back',
        'reversed' => 'chargeback reversed',
        'settled' => 'paid again',
        'open' => 'not recorded yet',
        'recorded' => 'recorded in Consho',
        'assigned' => 'assigned to a refund line',
    ],
    'reason' => 'Reason',
    // Money flows (3.6).
    'balanceLegend' => 'Balance',
    'movementsLegend' => 'Movements',
    'noMovements' => 'No money has moved for this order yet.',
    'balance' => [
        'claim' => 'Claim',
        'claimCancelled' => 'Claim (cancelled)',
        'received' => 'Paid',
        'refunded' => 'Paid back',
        'chargedBack' => 'Charged back',
        'outside' => 'Refunded at the payment provider, not recorded yet',
        'outstanding' => 'Open',
        'tooMuch' => 'Paid too much',
        'settled' => 'Settled',
    ],
    'movements' => [
        'payment' => 'Payment',
        'refund' => 'Refund',
        'correction' => 'Correction',
        'chargeback' => 'Chargeback',
        'chargebackReversal' => 'Chargeback reversed',
        'foreignRefund' => 'Refund at the payment provider',
    ],
    'providerId' => 'ID at the payment provider: %s',
    'of' => 'for the payment of %s on %s',
    'locked' => 'locked',
    'withdrawalLink' => 'Withdrawal %s',
    'complaintLink' => 'Complaint %s',
    'documentLink' => 'Invoice correction',
    'reductionLink' => 'Price reduction',
    'newPayment' => 'Record payment',
    'assignPayment' => 'Assign payment',
    'assignPaymentLabel' => 'Payment',
    'assignOption' => '%s of %s, %s left',
    'assignPaymentHelp' => 'This refund names no payment, so "Erstatten" at the payments shows too much as left. Choose the payment the money went back from. No money moves.',
    'noPaymentToAssign' => 'This refund names no payment, and no payment of the order has that much left. Check the amount of the refund.',
    'record' => 'Record in Consho',
    'occasion' => 'Occasion',
    'occasions' => [
        'overpaid' => 'Overpayment or double payment — no document, the invoice is right',
        'reduction' => 'Price reduction or goodwill — invoice correction over the amount, mailed to the customer',
        'whole' => 'The whole order goes back',
    ],
    'reductionDone' => 'The invoice correction is issued and sent to the customer.',
    'reductionUnmailed' => 'The invoice correction is issued; the mail to the customer did not go out. It is with the order\'s documents.',
    'assign' => 'Assign to a line',
    'row' => 'Refund line',
    'noDocuments' => 'For an overpayment, recording books the money only, without a document. For a price reduction, Consho also issues an invoice correction and mails it to the customer. If the whole order goes back, cancel the order or process the withdrawal first.',
    'recordCancelled' => 'The order is cancelled and its cancellation invoice issued. Recording books the refund as the money paid back for this cancellation.',
    'toWithdrawal' => 'To withdrawal %s',
    'toWithdrawalHelp' => 'A withdrawal of this order is waiting for its refund. If this refund belongs to it, pay back there: it is ticked there already, and the withdrawal creates the invoice correction. Until then it cannot be recorded, or the withdrawal would have nothing left to refund.',
    'toComplaint' => 'To complaint %s',
    'toComplaintHelp' => 'A complaint about this order (rescission or price reduction) is waiting for its refund. If this refund belongs to it, pay back there: it is ticked there already, and the complaint creates the invoice correction. Until then it cannot be recorded, or the complaint would have nothing left to refund.',
    'noRows' => 'No open refund line of this amount to assign it to.',
    'claim' => [
        'legend' => 'Claim payment',
        'help' => 'The customer receives a request to pay the open amount by this day, with the link to pay. The day becomes the order\'s payment term: only after it do the note on overdue payments and the resting of subscriptions and digital content apply.',
        'day' => 'Payable by',
        'submit' => 'Claim payment',
    ],
    'done' => [
        'record' => 'The refund is recorded in Consho.',
        'assign' => 'The refund is assigned to the line.',
        'assignPayment' => 'The refund is assigned to the payment.',
        'claim' => 'The payment request has been sent.',
    ],
    'refused' => [
        'notClaimable' => 'There is nothing to claim for this order: the chargeback was reversed or paid again.',
        'invalidDate' => 'Please enter a valid date.',
        'notFuture' => 'Please choose a day in the future.',
        'mailNotSent' => 'The payment term is set, but the payment request could not be sent. The reason is in the system log.',
        'stateChanged' => 'The refund has been recorded or assigned meanwhile.',
        'withdrawalOpen' => 'A withdrawal of this order is waiting for its refund. Please pay this refund back there.',
        'complaintOpen' => 'A complaint about this order is waiting for its refund. Please pay this refund back there.',
        'exceeds' => 'The refund is higher than what is left of the payment. Please check the payment provider\'s account.',
        'rowNotAssignable' => 'This line cannot be assigned to the refund: another amount, or it is settled already.',
        'paymentNotAssignable' => 'The refund cannot be assigned to this payment: it has no longer that much left, or the refund is assigned already.',
        'occasionMissing' => 'Please choose the occasion of the refund.',
        'occasionWhole' => 'If the whole order goes back, that is the cancellation of the order or a withdrawal. Nothing was recorded here.',
        'reductionNoInvoice' => 'This order has no invoice yet; a price reduction has nothing to correct.',
        'reductionExceeds' => 'The refund exceeds what the goods lines are still worth; it cannot be recorded as a price reduction.',
        'reductionNumberRange' => 'The number range for the invoice correction is missing. Nothing was recorded.',
    ],
];
$GLOBALS['TL_LANG']['tl_consho_order']['deferBack'] = 'Back';
$GLOBALS['TL_LANG']['tl_consho_order']['deferLegend'] = 'Payment term';
$GLOBALS['TL_LANG']['tl_consho_order']['deferDate'] = 'New payment term';
$GLOBALS['TL_LANG']['tl_consho_order']['deferHelp'] = 'Until now by %s. Only a later day; the invoice keeps its date, the customer gets no mail. A subscription resting only for this order runs again at once.';
$GLOBALS['TL_LANG']['tl_consho_order']['deferSubmit'] = 'Move';
$GLOBALS['TL_LANG']['tl_consho_order']['deferDone'] = 'The payment term has been moved.';
$GLOBALS['TL_LANG']['tl_consho_order']['deferNotPossible'] = 'This order has no open payment term: it is paid, cancelled or has no term.';
$GLOBALS['TL_LANG']['tl_consho_order']['deferRefused'] = [
    'notDeferrable' => 'This order has no open payment term.',
    'invalidDate' => 'Please choose a valid date.',
    'notLater' => 'The new payment term must be after the current one.',
];

// A mistyped address, corrected on a page of its own
$GLOBALS['TL_LANG']['tl_consho_order']['correctEmail'] = ['Correct email', 'Correct the email address of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['emailLegend'] = 'Email address';
$GLOBALS['TL_LANG']['tl_consho_order']['emailExplain'] = 'All links to the order sent so far stop working. Documents already issued and the customer account stay as they are.';
$GLOBALS['TL_LANG']['tl_consho_order']['emailVouchers'] = 'A gift voucher was issued from this order and can still be redeemed. Whoever has already received the code can go on using it. It is not sent again.';
$GLOBALS['TL_LANG']['tl_consho_order']['emailNew'] = 'New email address';
$GLOBALS['TL_LANG']['tl_consho_order']['emailCurrent'] = 'The order currently has: %s';
$GLOBALS['TL_LANG']['tl_consho_order']['emailReason'] = 'Reason';
$GLOBALS['TL_LANG']['tl_consho_order']['emailReasonHelp'] = 'The reason is written to the system log. Do not enter names or addresses.';
$GLOBALS['TL_LANG']['tl_consho_order']['emailSend'] = 'Send the order confirmation with a new link to the new address right away';
$GLOBALS['TL_LANG']['tl_consho_order']['emailSubmit'] = 'Correct';
$GLOBALS['TL_LANG']['tl_consho_order']['emailDone'] = 'The email address of order %s is now %s.';
$GLOBALS['TL_LANG']['tl_consho_order']['emailRefused'] = [
    'notCorrectable' => 'The customer data of this order has been anonymised.',
    'invalid' => 'Please enter a valid email address.',
    'unchanged' => 'The order already has this address.',
    'noReason' => 'Please enter a reason.',
];

// D-1: a status must not claim what payments and deliveries do not bear out.
$GLOBALS['TL_LANG']['tl_consho_order']['statusRefused'] = 'The status "%s" cannot be set: %s.';
$GLOBALS['TL_LANG']['tl_consho_order']['digitalAddressUnconfirmed'] = 'The digital goods of this order went to %s — an address nobody has confirmed yet. Here the mail is the way of delivery: if the customer says nothing arrived, check the address first.';
$GLOBALS['TL_LANG']['tl_consho_order']['statusUnmet'] = [
    'paymentSettled' => '%s are still outstanding',
    'refundDue' => '%s have to be refunded',
    'deliverySettled' => 'not reported shipped: %s',
    'nothingShipped' => 'goods have already shipped — that is a withdrawal or a return, not a cancellation',
];
// dev#1: a cancellation cancels the invoice too — only where that works whole and numbered.
$GLOBALS['TL_LANG']['tl_consho_order']['cancelInvoiceRefused'] = [
    'corrected' => 'the invoice already has an invoice correction. A cancellation would reverse the whole invoice and credit the corrected part a second time — settle the remaining items through "Withdrawals"',
    'numberRangeMissing' => 'the shop has no number range for cancellation numbers, so the invoice would stay standing. Create one under "Shop configurations → Number ranges" or with "Create the missing number ranges" on the setup page',
];
$GLOBALS['TL_LANG']['tl_consho_order']['resendAnonymized'] = 'The confirmation of order %s was not sent: the customer data has been anonymised after the retention period.';
$GLOBALS['TL_LANG']['tl_consho_order']['resendNoOrderPage'] = 'The confirmation of order %s was not sent: the start point of the shop has no order page, and the mail would link nowhere.';

/*
 * Labels for the three signals in the list row. They go into the title
 * attribute — colour alone does not carry the meaning, and red-green is the
 * most common colour blindness of all.
 */
$GLOBALS['TL_LANG']['tl_consho_order']['signalsColumn'] = 'Status';
$GLOBALS['TL_LANG']['tl_consho_order']['kindColumn'] = 'Kind';

$GLOBALS['TL_LANG']['tl_consho_order']['customerColumn'] = 'Customer';

$GLOBALS['TL_LANG']['tl_consho_order']['signals'] = [
    'status' => [
        'none' => 'No status set',
    ],
    // What the order is, by the kinds of its product lines.
    'kind' => [
        'physical' => 'Goods',
        'digital' => 'Digital',
        'service' => 'Service',
        'voucher' => 'Voucher',
        'mixed' => 'Mixed: %s',    ],
    'payment' => [
        'open' => 'Payment: open',
        'partial' => 'Payment: partly received',
        'paid' => 'Payment: received',
        'overpaid' => 'Payment: overpaid — money has to go back',
        'refunded' => 'Payment: refunded',
        'partlyRefunded' => 'Payment: received, partly refunded',
        'nothingDue' => 'Payment: nothing due',
    ],
    'delivery' => [
        'open' => 'Delivery: open',
        'progress' => 'Delivery: partly shipped',
        'attention' => 'Delivery: check',
        'done' => 'Delivery: complete',
        // Keyed by the kind of what is still open (OrderLabelListener).
        // Released, a service or digital line counts as delivered (DigitalRelease reports it).
        'service' => 'Service: not yet released',
        'digital' => 'Digital: not yet released',
        'voucher' => 'Voucher: not yet issued',
        'nothingLeft' => 'Delivery: nothing left open',
        // In place of "service" and "digital" where the release is still to come.
        'serviceAwaitingPayment' => 'Service: awaiting payment',
        'serviceReleasedOn' => 'Service: released on %s',
        'digitalAwaitingPayment' => 'Digital: awaiting payment',
        'digitalReleasedOn' => 'Digital: released on %s',
    ],
];
$GLOBALS['TL_LANG']['tl_consho_order']['remainderDeliveryDays'] = ['Remainder after a partial delivery (working days)', 'Empty: the shop default. Applies to the invoice issued with the first parcel.'];
$GLOBALS['TL_LANG']['tl_consho_order']['digitalConsentAt'] = ['Consented to early start', 'When the customer consented to digital content being supplied before the withdrawal period ends and confirmed losing the right of withdrawal by it. Empty: not given or not asked — digital lines are then released only after the period.'];
$GLOBALS['TL_LANG']['tl_consho_order']['servicePeriodFrom'] = ['Service period from', 'For a follow-up order: the start of the period billed.'];
$GLOBALS['TL_LANG']['tl_consho_order']['servicePeriodUntil'] = ['Service period until', 'For a follow-up order: the end of the period billed.'];
$GLOBALS['TL_LANG']['tl_consho_order']['origin'] = ['Import information', 'Brought over from a previous shop, with the old ID and invoice, or placed through Consho Connect.'];
$GLOBALS['TL_LANG']['tl_consho_order']['originConnect'] = 'Placed through Consho Connect';
$GLOBALS['TL_LANG']['tl_consho_order']['originImport'] = 'Imported from “%s”, ID there %s';
$GLOBALS['TL_LANG']['tl_consho_order']['originInvoice'] = 'old invoice %s';
$GLOBALS['TL_LANG']['tl_consho_order']['originStatus'] = 'old status “%s”';
$GLOBALS['TL_LANG']['tl_consho_order']['originDate'] = 'imported on %s';
$GLOBALS['TL_LANG']['tl_consho_order']['subscription'] = ['Follow-up order of subscription', 'Empty for a purchase. Set when the order bills a period of a subscription.'];
$GLOBALS['TL_LANG']['tl_consho_order']['businessCustomer'] = ['Business customer', 'Counted as a business at the purchase: net price group or verified VAT ID. No consent is asked of a business customer.'];
$GLOBALS['TL_LANG']['tl_consho_order']['pricesNet'] = ['Shown net', 'The buyer was shown net prices (shop for businesses or net price group). The confirmation, the order page and the invoice then state the unit prices net.'];
$GLOBALS['TL_LANG']['tl_consho_order']['entitlements'] = ['Entitlements', 'Entitlements from the digital lines of order ID %s'];
$GLOBALS['TL_LANG']['tl_consho_order']['captureWithdrawal'] = ['Record withdrawal', 'Record withdrawal'];
$GLOBALS['TL_LANG']['tl_consho_order']['addressesFrozen'] = 'These fields are locked: customer and billing address after an invoice, the delivery address after a delivery or a delivery note or where there are no goods to send, the period for the remainder after the invoice or once nothing is left to ship, and everything but the status in a status that locks or completes the order. An invoice is corrected by an invoice correction, not here.';
$GLOBALS['TL_LANG']['tl_consho_order']['fieldsFixed'] = 'Email and country cannot be changed on the order. Correct the email address in the list of orders with "Correct email". If the country is wrong, cancel the order and have the customer order again.';
$GLOBALS['TL_LANG']['tl_consho_order']['editNotice'] = 'Only %s can be edited here. Everything else is the state at the purchase.';
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeSingle'] = 'Only %s can be edited here. Everything else is the state at the purchase.';
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeAnd'] = ' and ';
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeParts'] = ['status' => 'the status', 'remainder' => 'the period for the remainder', 'customer' => 'customer and billing address', 'shipping' => 'the delivery address'];
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeInvoice'] = 'Customer and billing address are locked because an invoice has been issued; an invoice is corrected by an invoice correction.';
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeDelivery'] = 'The delivery address is locked because a delivery has been recorded or a delivery note issued.';
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeNoParcel'] = 'The delivery address is locked because there are no goods to send — digital goods, services and vouchers go into no parcel.';
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeRemainderInvoiced'] = 'The period for the remainder is locked: it applies to the invoice only, and that has been issued.';
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeRemainderComplete'] = 'The period for the remainder is locked because nothing is left to ship.';
$GLOBALS['TL_LANG']['tl_consho_order']['editNoticeHeld'] = 'The status "%s" locks the order. The status itself stays editable, for instance to follow a later refund or to undo a status set by mistake.';
$GLOBALS['TL_LANG']['tl_consho_order']['memberGuest'] = 'Guest';
$GLOBALS['TL_LANG']['tl_consho_order']['memberMissing'] = 'no longer exists (ID %d)';
$GLOBALS['TL_LANG']['tl_consho_order']['customerType'] = ['Customer type at the purchase', 'How the shop was set at the purchase. Empty for older orders: the shop setting applies to them.'];
$GLOBALS['TL_LANG']['tl_consho_order']['customerTypes'] = ['consumer' => 'Consumers', 'business' => 'Businesses only (B2B)'];
$GLOBALS['TL_LANG']['tl_consho_order']['withdrawalDays'] = ['Withdrawal period at the purchase (days)', 'The shop\'s period at the purchase. A later change at the shop does not move it. Empty for older orders: the shop setting applies to them.'];
$GLOBALS['TL_LANG']['tl_consho_order']['withdrawalGraceDays'] = ['Delivery allowance at the purchase (days)', 'The shop\'s allowance at the purchase. Empty for older orders: the shop setting applies to them.'];
