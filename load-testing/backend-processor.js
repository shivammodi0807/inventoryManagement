// Artillery hook: keep the latest XSRF-TOKEN cookie in a variable so requests can
// send it back as the X-XSRF-TOKEN header, exactly like axios does in the browser.
function captureXsrfToken(requestParams, response, context, ee, next) {
  const cookies = [].concat(response.headers["set-cookie"] || []);
  for (const cookie of cookies) {
    const match = /^XSRF-TOKEN=([^;]+)/.exec(cookie);
    if (match) {
      context.vars.xsrfToken = decodeURIComponent(match[1]);
    }
  }
  return next();
}

module.exports = { captureXsrfToken };
