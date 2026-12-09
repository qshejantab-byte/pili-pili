# Usability review with restaurant staff

> **No staff member has used PILI POS yet.** This page lists the screens to evaluate with them and what to watch. It does not list problems: those come from watching people work, not from guesses made during development.

**When:** during training or the rehearsal, before the pilot (`PILOT_ACCEPTANCE.md` part H).
**Where:** on the venue's own devices, at the place where the person works.
**Who:** at least two waiters, one cashier, one manager and the person who counts stock. Include someone who prefers French and someone not used to tablets.

## How to run a session (about 20 minutes per person)
1. Give the **task**, not the steps: "Table 5 wants two beers and a pizza", not "tap Families".
2. Watch without helping. Step in only if the person is blocked for more than a minute, and write it down as "needed help".
3. Note what they **did and said**, not your opinion of the screen.
4. At the end ask: "What was the hardest part?" and "What did you expect that did not happen?"

Use practice tables, and void or pay every practice order.

## Screens to evaluate

### Priority 1: used all day, or a mistake costs money
| # | Screen | Who | Task to give | What to watch |
|---|---|---|---|---|
| 1 | **Sign in** | Everyone | Sign in on a shared device, then log out | Time taken; wrong PINs; whether they log out |
| 2 | **Tables** | Waiter | Find your free tables, open one | Do they understand the table states and colours? |
| 3 | **Order** (families, items, Send) | Waiter | Take a real-size order of 6 to 8 items with one note on an item and one for the whole order | Time to find each family; wrong taps; do they tell the two notes apart? Do they remember to Send? |
| 4 | **Void** (sent item) | Manager | Cancel one beer of two sent (counted stock), then one dish without counted stock | Do they read "What will happen"? Can they explain it back? Is Back to stock or Wasted chosen correctly? List reason or typed reason? |
| 5 | **Bill & pay** | Cashier | Print a bill, take cash with change, then a part payment | Amount typed correctly; change understood; what is left to pay understood |
| 6 | **Offline screen** | Waiter, cashier | With the internet unplugged: take an order, send it, take cash, then return to the normal POS | Do they find **Work offline** alone? Do they know what must wait? |
| 7 | **Till shift** | Cashier | Open with a float, close with a counted amount | Do they understand the difference shown? |

### Priority 2: used daily by fewer people
| # | Screen | Who | Task to give | What to watch |
|---|---|---|---|---|
| 8 | **Move an order** | Manager / waiter allowed | Move a table's order to a free table | Do they understand why a busy table cannot be chosen? |
| 9 | **Split and discount** | Cashier / manager | Split a bill for two friends; give 10 % with a reason | Are the items on the right bill? |
| 10 | **Print status** | Manager | A printer is switched off: find the ticket and print it elsewhere | Do they find it, and avoid sending the order again? |
| 11 | **Day close** | Manager | Close a practice day | Can they tell closing a shift from closing the day? Do they understand why closing is refused? |
| 12 | **Electronic payments** | Manager | Confirm a practice card or MoMo payment by hand (no real money) | Do they check the money arrived first? |
| 12b | **Voids** (review) | Manager | Approve one practice void; reject another with a reason | Do they read who voided it? Do they understand the item comes back on the order (or not, if paid)? |
| 13 | **Front office / back office switch** | Manager | Go to Stock, then return to the tables | Do they find the switch? |
| 14 | **Stock** | Storekeeper | Receive a delivery; record waste; count an item | Correct unit and amount; Receive, Adjust and Count not confused |
| 15 | **Correct a paid bill / reverse a payment** | Manager | A paid bill has an item that was not served | Can they finish it with the guide only? |

### Priority 3: set-up and occasional use
| # | Screen | Who | Task to give | What to watch |
|---|---|---|---|---|
| 16 | **Products** | Manager | Add an item, its price and department, and count its stock | Is "Each item sold uses" understood (1 bottle, 50 ml, 0.25 kg)? |
| 17 | **Reports and Home** | Owner | "How much did we sell yesterday, and who cancelled what?" | Finds the answer alone; figures understood |
| 18 | **Users and Roles** | Owner | Create a waiter; allow one person to void | Right permission chosen |
| 19 | **Sync issues** | Manager | Handle one practice conflict after an outage | Is the reason understood before choosing? |
| 20 | **Pricing** | Manager | Set a happy hour | Does the preview match what they expect? |

## For every screen
- [ ] Readable at arm's length, in the venue's real light (dark room, terrace in sun)
- [ ] Buttons easy to hit with one hand, standing, with wet or cold fingers
- [ ] Words understood in English **and** in French by the people who will use them
- [ ] Error messages: can the person say what to do next?

## Record
| Date | Person (role) | Screen # | Device | Done alone? | What happened | Severity |
|---|---|---|---|---|---|---|
| | | | | ☐ yes ☐ with help ☐ no | | |

**Severity:** **A** = wrong money, wrong order or lost work possible (fix before the pilot) · **B** = slow or needs help every time (fix before go-live) · **C** = a wish (decide later).

A change is made when a **severity A** is seen once, or the same **B** is seen with two people.
