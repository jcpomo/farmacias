'use client'

import type { CenterStep } from '../schemas/form'

import { Step1Fields } from './Step1Fields'
import { Step2Fields } from './Step2Fields'
import { Step3Fields } from './Step3Fields'
import { Step4Fields } from './Step4Fields'
import { Step5Fields } from './Step5Fields'
import { Step6Fields } from './Step6Fields'
import { Step7Fields } from './Step7Fields'
import type { StepFieldsProps } from './types'

/** El paso pedido del asistente. Va dentro de un `FormProvider` de `CenterForm`. */
export function CenterStepFields({ step, ...props }: StepFieldsProps & { step: CenterStep }) {
  switch (step) {
    case 1:
      return <Step1Fields {...props} />
    case 2:
      return <Step2Fields {...props} />
    case 3:
      return <Step3Fields {...props} />
    case 4:
      return <Step4Fields {...props} />
    case 5:
      return <Step5Fields {...props} />
    case 6:
      return <Step6Fields {...props} />
    case 7:
      return <Step7Fields {...props} />
  }
}
