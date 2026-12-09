import { tk } from '@/i18n'

// Smart Freezer AI training state of a product (App\Services\ProductMapping\FreezerAiTrainingStatus), shown on the
// freezer Product Mapping: the chip on a basket cell, the picker, the banner and the Bind prompt. A product with no
// entry is trained. Labels are tk() keys: show them with $t() / t().
export const AI_TRAINING_STATES = {
  none: {
    label: tk('Not trained'),
    hint: tk('No photos were sent to the service provider for this product, so the freezer AI cannot recognise it. Submit them on Product → Edit → Smart Freezer AI Training.'),
    tone: 'red',
  },
  draft: {
    label: tk('Photos not sent'),
    hint: tk('AI Training photos are saved but were never sent to the service provider. Submit them on Product → Edit → Smart Freezer AI Training.'),
    tone: 'red',
  },
  error: {
    label: tk('Training error'),
    hint: tk('The service provider refused the AI Training application with a reason to fix. See Product → Edit → Smart Freezer AI Training.'),
    tone: 'red',
  },
  declined: {
    label: tk('Training declined'),
    hint: tk('The service provider declined this product. See their reason on Product → Edit → Smart Freezer AI Training.'),
    tone: 'red',
  },
  no_answer: {
    label: tk('No answer · send again'),
    hint: tk('The AI Training application got no answer from the service provider. Send it again on Product → Edit → Smart Freezer AI Training.'),
    tone: 'amber',
  },
  waiting: {
    label: tk('Waiting for approval'),
    hint: tk('Sent to the service provider and not approved yet. The AI recognises it once they approve.'),
    tone: 'amber',
  },
  not_on_list: {
    label: tk('Not on AI\'s list'),
    hint: tk('Its barcode is not in the service provider\'s library, so the AI cannot recognise it. Check SKU Links or Product → Edit → Smart Freezer AI Training.'),
    tone: 'red',
  },
}

export function aiTrainingInfo(state) {
  return state ? AI_TRAINING_STATES[state] || null : null
}

export function aiTrainingChipClass(state) {
  const info = aiTrainingInfo(state)
  return info && info.tone === 'red'
    ? 'border-red-300 bg-red-50 text-red-700'
    : 'border-amber-300 bg-amber-50 text-amber-800'
}

// Where a person fixes it: the product's AI Training section.
export function aiTrainingUrl(productId) {
  return '/products/' + productId + '/edit#ai-training'
}
