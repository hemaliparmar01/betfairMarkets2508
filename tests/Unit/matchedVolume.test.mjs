import test from 'node:test';
import assert from 'node:assert/strict';
import { matchedBook, matchedAmount, renderMatchedVolume } from '../../resources/users/js/matchedVolume.js';
test('market totals cannot mix markets, use missing data, or count duplicated runners twice', () => {
 const runner={marketId:'win',runnerId:1,matched:4500};
 assert.equal(matchedBook([runner,runner,{marketId:'win',runnerId:2,matched:5500}]),10000);
 assert.equal(matchedBook([runner,{...runner,marketId:'place'}]),null);
 assert.equal(matchedBook([{...runner,matched:null,backSize:1000}]),null);
 assert.equal(matchedAmount(null),'—'); assert.equal(matchedAmount(0),'0');
});
test('missing, warming and stale horse volume never fabricate a 5m pressure signal', () => {
 assert.match(renderMatchedVolume({}),/Provider volume unavailable/);
 assert.match(renderMatchedVolume({matched:100}),/5m history pending/);
 assert.match(renderMatchedVolume({matched:100,matched_volume:{new_5m:10,observed_at:100}},200),/Volume delayed/);
});
test('bounded matched trend and pressure use the server full-window calculation', () => {
 const html=renderMatchedVolume({matched:400,matched_volume:{share_pct:50,new_5m:300,inflow_share_pct:33.333,direction:'back',score:33.333,window_seconds:300,observed_at:700,trend:[100,200,400]}},700);
 assert.match(html,/5m \+£300 \(33.3%\) · Back pressure/);
 assert.match(html,/<polyline/);
 assert.match(html,/not trade direction or a prediction/);
});
