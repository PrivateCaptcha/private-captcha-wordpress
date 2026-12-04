export function clickReenabledSubmit(submit) {
  // Keep the CAPTCHA unsolved. Enable and click in the same browser task so
  // a late CAPTCHA init cannot re-disable Submit between the two actions.
  return submit.evaluate((button) => {
    button.disabled = false;
    button.click();
  });
}
